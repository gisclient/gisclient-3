<?php

define('SKIP_INCLUDE', true);
require_once __DIR__ . '/../../bootstrap.php';
require_once ROOT_PATH . 'lib/i18n.php';

// MapScript workers can retain errors from a previous request.
ms_ResetErrorList();

use GisClient\Author\Security\Guard\BasicAuthAuthenticator;
use GisClient\Author\Security\LayerAuthorizationChecker;
use GisClient\Author\Security\OwsBasicAuthentication;
use GisClient\Author\Utils\DebugLevel;
use GisClient\Author\Utils\FeatureInfoGml;
use GisClient\Author\Utils\OwsHandler;
use Symfony\Component\HttpFoundation\Request;

$gcService = GCService::instance();
$gcService->startSession(true);

if (!defined('GC_SESSION_NAME')) {
    throw new Exception('Undefined GC_SESSION_NAME in config');
}

// dirotta una richiesta PUT/DELETE GC_EDITMODE
if (($_SERVER['REQUEST_METHOD'] == 'POST' && strpos($_SERVER['REQUEST_URI'], 'GC_EDITMODE=') !== false) || $_SERVER['REQUEST_METHOD'] == 'PUT' || $_SERVER['REQUEST_METHOD'] == 'DELETE') {
    include "./include/putrequest.php";
    exit(0);
}

// dirotta una richiesta POST di tipo OLWFS al cgi mapserv, per bug su loadparams
if (!empty($_REQUEST['gcRequestType']) && $_SERVER['REQUEST_METHOD'] == 'POST' && $_REQUEST['gcRequestType'] == 'OLWFS') {
    $url = MAPSERVER_URL . 'map=' . ROOT_PATH . 'map/' . $_REQUEST['PROJECT'] . '/' . $_REQUEST['MAP'] . '.map';
    $postFields = file_get_contents('php://input');
    $owsHandler = new OwsHandler();
    $owsHandler->post($url, $postFields);
    exit(0);
}

if (defined('DEBUG') && DEBUG == true) {
    ini_set('display_errors', 'On');
    error_reporting(E_ALL ^ E_NOTICE);
}

$objRequest = ms_newOwsrequestObj();
$skippedParams = [];
$invertedAxisOrderSrids = INVERTED_AXIS_ORDER_SRIDS;

foreach ($_REQUEST as $k => $v) {
    // SLD parameter is handled later (to work also with getlegendgraphic)
    // skipping this parameter does avoid a second request made by mapserver
    //
    // filter handling is delayed, for issues with axis ordering
    //
    // transparent handling is delayed in order to check, if the target format
    // really supports tranparent pixels
    if (in_array(strtolower($k), ['sld', 'filter', 'transparent'])) {
        $skippedParams[strtolower($k)] = $v;
        continue;
    }
    
    if (is_string($v)) {
        $objRequest->setParameter($k, stripslashes($v));
    }
}

$parameterName = null;
$requestedFormat = strtolower($objRequest->getValueByName('format'));
// avoid that transparent is requested, when the format does not support
// transparency
if (!empty($skippedParams['transparent'])) {
    if (strtolower($skippedParams['transparent']) == 'true') {
        if ($requestedFormat == 'image/jpeg') {
            unset($skippedParams['transparent']);
        }
    }
}
if (isset($skippedParams['transparent'])) {
    if (is_string($skippedParams['transparent'])) {
        print_debug('apply transparent="' . stripslashes($skippedParams['transparent']) . '"', null, 'system');
        $objRequest->setParameter('transparent', stripslashes($skippedParams['transparent']));
        unset($skippedParams['transparent']);
    }
}

// recupero lista layer dal parametro layers
$layersParameter = null;
if (strtolower($objRequest->getValueByName('service')) == 'wms') {
    $parameterName = 'LAYERS';
    $layersParameter = $objRequest->getValueByName('layers');
    if ($requestedFormat == 'kmz') {
        // KMZ is requested as KML and packaged later on
        // this is dome in this way to allow icons to be bundeled
        // in the ZIP archive
        $objRequest->setParameter('format', 'kml');
    }
} elseif (strtolower($objRequest->getValueByName('service')) == 'wfs') {
    $parameterName = 'TYPENAME';
    $layersParameter = $objRequest->getValueByName('typename');
    if (isset($skippedParams['filter'])) {
        $owsHandler = new OwsHandler();
        $prunedFilter = $owsHandler->pruneSrsFromFilter($skippedParams['filter'], $invertedAxisOrderSrids);
        $objRequest->setParameter('filter', $prunedFilter);
    }
} elseif ($objRequest->getValueByName('request') == '') {
    // WFS request is invalid. Missing or invalid service parameter
    //   see http://cite.opengeospatial.org/teamengine/listings/srv_local_teamengine-prod_TE_BASE_scripts_wfs_1.1.0_ctl_main.html#wfs:wfs-1.1.0-Basic-GetCapabilities-tc7
    print_debug('Invalid request: Request GetCapabilities without service parameter');
    error_log("Empty request");
    
    header("Content-Type: application/xml");
    echo <<<EOL
<?xml version="1.0" encoding="UTF-8"?>
<ows:ExceptionReport xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:ows="http://www.opengis.net/ows" version="1.1.0" language="en-US" xsi:schemaLocation="http://www.opengis.net/ows http://schemas.opengis.net/ows/1.0.0/owsExceptionReport.xsd">
  <ows:Exception exceptionCode="InvalidParameterValue" locator="request">
    <ows:ExceptionText>msWFSDispatch(): WFS server error. WFS request not enabled. Check wfs/ows_enable_request settings.</ows:ExceptionText>
  </ows:Exception>
</ows:ExceptionReport>
EOL;
    die();
}

$project = $objRequest->getvaluebyname('project');
$requestService = strtolower($objRequest->getValueByName('service'));
$requestRequest = strtolower($objRequest->getValueByName('request'));

$isGetLegendGraphicRequest = $requestRequest == 'getlegendgraphic';

$httpRequest = Request::createFromGlobals();
$usesBasicAuthentication = OwsBasicAuthentication::isRequested($httpRequest);
$requestAuthorizations = null;
if ($usesBasicAuthentication) {
    try {
        $basicAuthHandler = OwsBasicAuthentication::authenticate($httpRequest, \GCApp::getUserProvider());
    } catch (\Exception $exception) {
        header('WWW-Authenticate: Basic realm="Gisclient"');
        header('HTTP/1.0 401 Unauthorized');
        echo '<h1>Authorization required</h1>';
        exit(0);
    }
}

$mapObjFactory = \GCApp::getMsMapObjFactory();
$oMap = $mapObjFactory->from($objRequest);

// Il mapfile porta CONFIG 'MS_ERRORFILE' solo quando e' stato generato con
// DEBUG attivo, quindi in produzione gli errori di MapServer durante
// owsdispatch() — connessioni PostGIS, SLD non applicabili, layer mancanti —
// non vengono scritti da nessuna parte. Con "stderr" finiscono nel log del
// container, senza toccare lo stdout: lo stream binario dell'immagine resta
// intatto.
//
// Livello 1 = solo errori. Da 2 in su MapServer aggiunge i tempi per layer;
// il dump della SQL generata dal driver PostGIS arriva solo ai livelli alti,
// fino a 5. Con GC_DEBUG_ALLOW_REQUEST attivo il livello si alza per la
// singola richiesta con &GC_DEBUG=<n>.
//
// Il livello della mappa non si propaga ai layer, e il mapfile non lo imposta:
// senza applicarlo anche a ognuno di essi il driver PostGIS resta muto. Si fa
// solo da 2 in su, per lasciare pulito il livello predefinito.
$msDebugLevel = DebugLevel::resolve();

$applyDebugLevel = function ($map) use ($msDebugLevel): void {
    $map->setConfigOption('MS_ERRORFILE', 'stderr');
    $map->set('debug', $msDebugLevel);

    if ($msDebugLevel > 1) {
        for ($layerIndex = 0; $layerIndex < $map->numlayers; $layerIndex++) {
            $map->getLayer($layerIndex)->set('debug', $msDebugLevel);
        }
    }
};

$applyDebugLevel($oMap);

if ($usesBasicAuthentication) {
    // Never use or overwrite layer permissions cached for a browser login.
    $checker = new LayerAuthorizationChecker(\GCApp::getDB(), $basicAuthHandler->getToken()->getUser());
    $authorizationResult = $checker->getLayers([
        'mapset_name' => $oMap->getMetaData('ows_title'),
    ], false);
    $requestAuthorizations = $authorizationResult['layer_authorizations'] ?? [];
} elseif (((!$gcService->has('GISCLIENT_USER_LAYER') || !\GCApp::getAuthenticationHandler()->isAuthenticated())
    && !empty($layersParameter) && empty($_REQUEST['GISCLIENT_MAP'])) ||
    $isGetLegendGraphicRequest) {
    $hasPrivateLayers = false;
    $layersArray = [];
    if ($isGetLegendGraphicRequest) {
        // Get layer from request without change $layersParameter value
        $layersArray = OwsHandler::getRequestedLayers($oMap, $objRequest, $objRequest->getValueByName('layer'));  // not layers
    } else {
        $layersArray = OwsHandler::getRequestedLayers($oMap, $objRequest, $layersParameter);
    }
    
    foreach ($layersArray as $layer) {
        $privateLayer = $layer->getMetaData('gc_private_layer');
        if (!empty($privateLayer)) {
            $hasPrivateLayers = true;
            break;
        }
    }
    
    if ($hasPrivateLayers) {
        // force recreation of authentication handler to use BasicAuthAuthenticator guard
        $authHandler = \GCApp::getAuthenticationHandler(null, new BasicAuthAuthenticator(), true);
        $isAuthenticated = $authHandler->isAuthenticated();

        // user does not have an open session, try to log in
        if (!$isAuthenticated) {
            $authHandler->login(Request::createFromGlobals());
            $isAuthenticated = $authHandler->isAuthenticated();
        }

        // user could not even log in, send correct headers and exit
        if (!$isAuthenticated) {
            print_debug('unauthorized access', null, 'system');
            header('WWW-Authenticate: Basic realm="Gisclient"');
            header('HTTP/1.0 401 Unauthorized');
            echo "<h1>Authorization required</h1>";
            exit(0);
        }

        // re-create mapobj to consider authenticated user
        $oMap = $mapObjFactory->from($objRequest);

        // la mappa e' nuova: il debug impostato sopra e' andato perso con
        // quella precedente e va riapplicato, altrimenti le GetLegendGraphic
        // e le GetMap senza GISCLIENT_MAP restano mute
        $applyDebugLevel($oMap);
        
        // get layers to populate session with GISCLIENT_USER_LAYER
        GCApp::getLayerAuthorizationChecker()->getLayers([
            'mapset_name' => $oMap->getMetaData('ows_title'), // use ows_title to avoid mapset with language key
        ]);
    }
}

$_gcUserLayers = $gcService->get('GISCLIENT_USER_LAYER') ?? [];
print_debug(sprintf(
    'GISCLIENT_USER_LAYER present=%s project=%s typename=%s layer_in_session=%s',
    $gcService->has('GISCLIENT_USER_LAYER') ? 'yes' : 'no',
    $project,
    (string)$layersParameter,
    isset($_gcUserLayers[$project][$layersParameter]) ? 'yes' : 'no'
), null, 'ows');
unset($_gcUserLayers);

// close the session, because all relevant data are already writte into it
$gcService->getSession()->save();

$format = $objRequest->getvaluebyname('format');
if (!empty($format)) {
    if ($oMap->selectOutputFormat($format) !== MS_SUCCESS) {
        header('HTTP/1.1 400 Bad Request');
        echo "<h1>Unsupported format</h1>";
        $numOutputFormats = $oMap->numoutputformats;
        if ($numOutputFormats > 0) {
            echo "<strong>List of available formats</strong>:";
            echo "<ul>";
            for ($fidx = 0; $fidx < $numOutputFormats; $fidx++) {
                echo sprintf('<li>%s</li>', $oMap->getOutputFormat($fidx)->name);
            }
            echo "</ul>";
        }
        exit(0);
    }
}

$resolution = $objRequest->getvaluebyname('resolution');
if (!empty($resolution) && $resolution != 72) {
    $oMap->set('resolution', (int)$objRequest->getvaluebyname('resolution'));
    $oMap->set('defresolution', 96);
}


// APPLY SLD FOR WMS REQUEST
if (strtolower($objRequest->getValueByName('service')) == 'wms' &&
    in_array($requestRequest, ['getlegendgraphic', 'getmap'])) {
    $db = GCApp::getDB();
    $i18n = new GCi18n($project, $objRequest->getvaluebyname('lang'));
    OwsHandler::applyWmsSld($db, $i18n, $oMap, $objRequest);
}

//CAMBIA EPSG CON QUELLO CON PARAMETRI DI CORREZIONE SE ESISTE
if ($objRequest->getvaluebyname('srsname')) {
    $objRequest->setParameter('srs', $objRequest->getvaluebyname('srsname'));// QUANTUM GIS PASSAVA SRSNAME... DA VERIFICARE
}
if ($objRequest->getvaluebyname('srs') && $oMap->getMetaData($objRequest->getvaluebyname('srs'))) {
    $objRequest->setParameter("srs", $oMap->getMetaData($objRequest->getvaluebyname('srs')));
}
if ($objRequest->getvaluebyname('srs')) {
    $srsParts = explode(':', strtolower($objRequest->getvaluebyname('srs')));
    $srs = "";
    if (count($srsParts) == 7) {
        // e.g.: 'urn:ogc:def:crs:EPSG::4306'
        $srs = $srsParts[4] . ':' . $srsParts[6];
    } elseif (count($srsParts) == 2) {
        // e.g.: 'EPSG:4306'
        $srs = $srsParts[0] . ':' . $srsParts[1];
    }
    $oMap->setProjection("+init=" . strtolower($srs));
}

if (!empty($_REQUEST['GCFILTERS'])) {
    // Security issue? If still used somewhere, reevaluate
    throw new \Exception("Scream test - should not be used anymore");

    $v = explode(',', stripslashes($_REQUEST['GCFILTERS']));
    for ($i = 0; $i < count($v); $i++) {
        [$layerName, $gcFilter] = explode('@', $v[$i]);

        $oLayer = $oMap->getLayerByName($layerName);
        if ($oLayer) {
            OwsHandler::applyGCFilter($oLayer, $gcFilter);
        }
    }
}

$layersToRemove = [];
$layersToInclude = [];
if (!empty($layersParameter)) {
    $layersArray = OwsHandler::getRequestedLayers($oMap, $objRequest, $layersParameter);
    
    // stabilisco i layer da rimuovere (nascosti, privati e con filtri obbligatori non definiti) e applico i filtri
    $layersToRemove = [];
    $layersToInclude = [];
    foreach ($layersArray as $layer) {
        //espressione per le label (0 le rimuove)
        $labelrequires = $objRequest->getvaluebyname('labelrequires');
        if (isset($labelrequires)) {
            $layer->set('labelrequires', $labelrequires);
        }

        //layer aggiunto x highlight
        $highlight = $objRequest->getvaluebyname('highlight');
        if (strtoupper($objRequest->getvaluebyname('request')) == 'GETMAP' && !empty($highlight)) {
            $layer->set('sizeunits', MS_PIXELS);
        }

        // layer privato
        $privateLayer = $layer->getMetaData('gc_private_layer');
        if (!empty($privateLayer)) {
            if (!OwsHandler::checkLayer($objRequest->getvaluebyname('project'), $objRequest->getvaluebyname('service'), $layer->name, $requestAuthorizations)) {
                array_push($layersToRemove, $layer->name); // al quale l'utente non ha accesso
                continue;
            }
            
            if (!\GCApp::getAuthenticationHandler()->isAuthenticated()) {
                array_push($layersToRemove, $layer->name); // al quale l'utente non ha accesso
                continue;
            }
        }
        $n = 0;

        if (!in_array($layer->name, $layersToRemove)) {
            array_push($layersToInclude, $layer->name);
        }
    }
    
    // rimuovo i layer che l'utente non può visualizzare
    foreach ($layersToRemove as $layerName) {
        $layer = $oMap->getLayerByName($layerName);
        $oMap->removeLayer($layer->index);
    }
    // aggiorno il parametro layers con i soli layers che l'utente può vedere
    $objRequest->setParameter($parameterName, implode(",", $layersToInclude));
    print_debug(sprintf(
        'layersToInclude=[%s] layersToRemove=[%s]',
        implode(',', $layersToInclude),
        implode(',', $layersToRemove)
    ), null, 'ows');
}
$gcService->saveAndClose();
//die;
// Cache part 1
$owsCacheTTL = defined('OWS_CACHE_TTL') ? OWS_CACHE_TTL : 0;
$owsCacheTTLOpen = defined('OWS_CACHE_TTL_OPEN') ? OWS_CACHE_TTL_OPEN : 0;
if ((isset($_REQUEST['REQUEST']) && strtolower($_REQUEST['REQUEST']) == 'getmap')
    || (isset($_REQUEST['request']) && strtolower($_REQUEST['request']) == 'getmap')) {
    if ($owsCacheTTL > 0 && isset($_SERVER['HTTP_IF_MODIFIED_SINCE']) && time() - strtotime($_SERVER["HTTP_IF_MODIFIED_SINCE"]) < $owsCacheTTL) {
        header('HTTP/1.1 304 Not Modified');
        die(); // Dont' return image
    }
}

if (strtoupper($objRequest->getvaluebyname('request')) == 'GETLEGENDGRAPHIC') {
    include './include/wmsGetLegendGraphic.php';
}

//SE NON SONO IN CGI CARICO I PARAMETRI
$sapi_type = php_sapi_name();
if (substr($sapi_type, 0, 3) != 'cgi') {
    if (strtolower($objRequest->getvaluebyname('service')) != "wfs" && $objRequest->type == -1) {
        $oMap->loadowsparameters($objRequest);
    }
}

/* Enable output buffer */
ms_ioinstallstdouttobuffer();

header('Access-Control-Allow-Origin: *');
/* Execute request */
$oMap->owsdispatch($objRequest);
$emptyHtmlResponse = false;
if ($requestService === 'wms' && $requestRequest === 'getfeatureinfo'
    && strtolower($objRequest->getValueByName('info_format')) === 'text/html') {
    // MapServer 7.6 can emit only this header when no feature matches and
    // HEADER/FOOTER are defined on layers rather than on WEB. Its header
    // stripping API leaves this short response untouched.
    $emptyHtmlResponse = preg_match('/\AContent-Type:\s*text\/html\s*\r?\n\r?\n\z/i', ms_iogetstdoutbufferstring()) === 1;
    if ($emptyHtmlResponse) {
        $error = ms_GetErrorObj();
        while ($error) {
            if ($error->code !== MS_NOERR && $error->code !== MS_NOTFOUND) {
                $emptyHtmlResponse = false;
                break;
            }
            $error = $error->next();
        }
    }
}
$contenttype = ms_iostripstdoutbuffercontenttype();
// Template rendering can emit an HTML header before failing and writing an
// XML exception with its own header. Keep the final type and remove both.
while ($nestedContentType = ms_iostripstdoutbuffercontenttype()) {
    $contenttype = $nestedContentType;
}
if ($emptyHtmlResponse) {
    $contenttype = 'text/html; charset=UTF-8';
}
print_debug(sprintf('owsdispatch done contenttype=%s', $contenttype), null, 'ows');
if (defined('DEBUG') && DEBUG == 1 && function_exists('Sentry\captureMessage')) {
    \Sentry\withScope(function (\Sentry\State\Scope $scope) use ($project, $layersParameter, $contenttype, $layersToInclude, $layersToRemove): void {
        $scope->setTag('ows.service', 'WFS');
        $scope->setTag('ows.project', $project ?? '');
        $scope->setExtra('typename', $layersParameter ?? '');
        $scope->setExtra('layers_include', $layersToInclude);
        $scope->setExtra('layers_remove', $layersToRemove);
        $scope->setExtra('response_content_type', $contenttype);
        \Sentry\captureMessage(
            sprintf('[ows.php] WFS dispatch: typename=%s contenttype=%s', $layersParameter, $contenttype),
            \Sentry\Severity::debug()
        );
    });
}
/* Send response with appropriate header */
if (substr($contenttype, 0, 6) == 'image/') {
    header('Content-Type: ' . $contenttype);

    // Prevent apache to zip imnage
    ini_set('zlib.output_compression', 0);

    $hasDynamicLayer = false;
    if (defined('DYNAMIC_LAYERS')) {
        $dynamicLayers = explode(',', DYNAMIC_LAYERS);
        foreach ($layersToInclude as $currentLayer) {
            if (in_array($currentLayer, $dynamicLayers)) {
                $hasDynamicLayer = true;
                break;
            }
        }
    }

    // Cache part 2
    if ($owsCacheTTL > 0) {
        // OL FIX: Prevent multiple request for the same layer. Fixed setting cache to 60 sec
        $cacheTime = gmdate("D, d M Y H:i:s", time() + $owsCacheTTL) . " GMT";
        $serverTime = gmdate("D, d M Y H:i:s", time()) . " GMT";
        header("Cache-Control: public, max-age={$owsCacheTTL}, pre-check={$owsCacheTTL} ");
        header("Pragma: public");
        header("Date: {$serverTime}");
        header("Cache-Control: max-age={$owsCacheTTL}");
        header("Last-Modified: {$serverTime}");
        header("Expires: {$cacheTime}");
    }
    ms_iogetStdoutBufferBytes();
} elseif (strstr($contenttype, 'google-earth')) {
    if ($requestedFormat == 'kmz' &&
        strtolower($objRequest->getValueByName('format')) == 'kml') {
        header("Content-Type: application/vnd.google-earth.kmz");
        $kmlString = ms_iogetstdoutbufferstring();
        $owsHandler = new OwsHandler();
        $kmzString = $owsHandler->assembleKmz($kmlString);
        header('Content-Disposition: attachment; filename="layerdata.kmz"');
        echo $kmzString;
    } else {
        header("Content-Type: $contenttype");
        header('Content-Disposition: attachment; filename="layerdata.kml"');
        ms_iogetStdoutBufferBytes();
    }
} elseif ($objRequest->getValueByName('outputformat') == 'GEOJSON') {
    ms_iostripstdoutbuffercontentheaders();
    header("Content-Type: application/json");
    
    ms_iogetStdoutBufferBytes();
} else {
    header('Content-Type: ' . ($contenttype ?: 'application/xml'));
    
    if ($emptyHtmlResponse) {
        echo '<!doctype html><html lang="en"><head><meta charset="UTF-8"><title>GetFeatureInfo</title></head><body><p>No matching features found.</p></body></html>';
    } elseif ($requestService === 'wms' && $requestRequest === 'getfeatureinfo'
        && strtolower($objRequest->getValueByName('info_format')) === 'application/vnd.ogc.gml') {
        echo FeatureInfoGml::toFeatureCollection(ms_iogetstdoutbufferstring());
    } else {
        ms_iogetStdoutBufferBytes();
    }
}

ms_ioresethandlers();
