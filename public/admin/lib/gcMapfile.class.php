<?php

/*
GisClient

Copyright (C) 2008 - 2010  Roberto Starnini - Gis & Web S.r.l. -info@gisweb.it

This program is free software; you can redistribute it and/or
modify it under the terms of the GNU General Public License
as published by the Free Software Foundation; either version 3
of the License, or (at your option) any later version.

This program is distributed in the hope that it will be useful,/ht
but WITHOUT ANY WARRANTY; without even the implied warranty of
MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
GNU General Public License for more details.

You should have received a copy of the GNU General Public License
along with this program; if not, write to the Free Software
Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA  02110-1301, USA.

*/

use GisClient\Author\LayerGroup;
use Symfony\Component\Yaml\Yaml;

class gcMapfile
{
    public $db;
    public $projectName = '';
    public $symbolText = '';
    public $layerText = '';
    public $mapTitle = '';
    public $mapAbstract = '';
    public $printMap = false;
    public $serviceOnlineresource = '';
    public $layersWithAccessConstraints = [];
    public $srsParams = [];
    public $epsgList;
    public $mapInfo = [];
    public $srsCustom = [];
    private $projectSrid;
    private $xCenter;
    private $yCenter;
    private $target;
    private $tinyOWSLayers = [];

    private $i18n;
    private $languageId;
    private $mpxCaches;
    private $mpxLayers;
    private $mapsetSrid;
    private $mapsetExtent;
    private $mapsetTitle;
    
    public function __construct($languageId = null, $target = 'public')
    {
        $this->db = GCApp::getDB();
        $this->languageId = $languageId;
        $this->target = $target;
    }
    
    public function __destruct()
    {
        unset($this->db);
        unset($this->filter);
    }

    public function writeMap($keytype, $keyvalue)
    {
        $sqlParams = [];
        $joinMapset = "";
        
        if ($keytype == "mapset") {    //GENERO IL MAPFILE PER IL MAPSET
            $filter = "mapset.mapset_name=:keyvalue";
            $joinMapset = "INNER JOIN " . DB_SCHEMA . ".mapset using (project_name) INNER JOIN " . DB_SCHEMA . ".mapset_layergroup using (mapset_name,layergroup_id)";
            $fieldsMapset = "mapset_layergroup.status as layergroup_status, mapset_name,mapset_title,mapset_extent,mapset_srid,mapset.maxscale as mapset_maxscale,mapset_def,mapset.private AS mapset_private";
            $sqlParams['keyvalue'] = $keyvalue;
                
            $sql = 'select project_name from ' . DB_SCHEMA . '.mapset where mapset_name=:mapset';
            $stmt = $this->db->prepare($sql);
            $stmt->execute([
                'mapset' => $keyvalue,
            ]);
            $projectName = $stmt->fetchColumn(0);
        } elseif ($keytype == "project") { //GENERO TUTTI I MAPFILE PER IL PROGETTO OPPURE UNICO MAPFILE PER PROGETTO
            $filter = "project.project_name=:keyvalue";
            if (defined('PROJECT_MAPFILE') && PROJECT_MAPFILE) {
                $joinMapset = "";
                $fieldsMapset = '1 as layergroup_status, project_name as mapset_name, project_title as mapset_title, project_srid as mapset_srid, null as mapset_extent';
            } else {
                $joinMapset = "INNER JOIN " . DB_SCHEMA . ".mapset using (project_name) INNER JOIN " . DB_SCHEMA . ".mapset_layergroup using (mapset_name,layergroup_id)";
                $fieldsMapset = "mapset_layergroup.status as layergroup_status, mapset_name,mapset_title,mapset_extent,mapset_srid,mapset.maxscale as mapset_maxscale,mapset_def,mapset.private AS mapset_private";
            }
            $sqlParams['keyvalue'] = $keyvalue;
            $projectName = $keyvalue;
        } elseif ($keytype == "layergroup") { //GENERO IL MAPFILE PER IL LAYERGROUP NEL SISTEMA DI RIF DEL PROGETTO (PREVIEW)
            $filter = "layergroup.layergroup_id=:keyvalue";
            $joinMapset = "";
            $fieldsMapset = "1 as layergroup_status, layergroup_name as mapset_name,layergroup_title as mapset_title,project.max_extent_scale as mapset_maxscale,layer.data_srid as mapset_srid,layer.data_extent as mapset_extent";
            $sqlParams['keyvalue'] = $keyvalue;
        } elseif ($keytype == "layer") { //GENERO IL MAPFILE PER IL LAYER NEL SISTEMA DI RIF DEL PROGETTO. CHIAVE UNIVOCA: MAPSET.LAYERGROUP.LAYER
            //echo "[$keytype=$keyvalue]";
            $filter = "(mapset.mapset_name || '.' || layergroup.layergroup_name || '.' || layer.layer_name)=:keyvalue";
            $joinMapset = "INNER JOIN " . DB_SCHEMA . ".mapset using (project_name) INNER JOIN " . DB_SCHEMA . ".mapset_layergroup using (mapset_name,layergroup_id)";
            $fieldsMapset = "1 as layergroup_status, layergroup_name as mapset_name,layergroup_title as mapset_title,project.max_extent_scale as mapset_maxscale,layer.data_srid as mapset_srid,layer.data_extent as mapset_extent";
            $sqlParams['keyvalue'] = $keyvalue;
        } elseif ($keytype = "print") { //GENERO UN MAPFILE PER LA STAMPA
            $fieldsMapset = "1 AS dummy";
            $_in = GCApp::prepareInStatement($keyvalue);
            $sqlParams = $_in['parameters'];
            $inQuery = $_in['inQuery'];

            $this->printMap = true;
            $filter = "project_name||'.'||theme_name||'.'||layergroup_name in (" . $inQuery . ")";
        }
        
        $sql = "SELECT project_name, {$fieldsMapset}, base_url, max_extent_scale, project_srid, xc, yc, 
                       outputformat_mimetype, theme_title, theme_name, theme_single, layergroup_name, layergroup_title,
                       layergroup_id, layergroup_description, layergroup_maxscale, layergroup_minscale, isbaselayer,
                       layergroup_single, tree_group, tiletype_id, owstype_id, layer_id, layer_name, layer_title, 
                       layer.hidden,layertype_id, project_title, set_extent
                FROM " . DB_SCHEMA . ".layer 
                INNER JOIN " . DB_SCHEMA . ".layergroup  using (layergroup_id) 
                INNER JOIN " . DB_SCHEMA . ".theme using (theme_id)
                INNER JOIN " . DB_SCHEMA . ".project using (project_name) " . $joinMapset . "
                LEFT JOIN " . DB_SCHEMA . ".e_outputformat using (outputformat_id)
                LEFT JOIN " . DB_SCHEMA . ".catalog using (catalog_id, project_name)
                WHERE {$filter}
                ORDER BY layer_order DESC, layergroup_order, layer_id;";
        //where ".$filter." order by theme_order desc, layergroup_order desc, layer_order desc;";   SERVE PER SCRIVERE I LAYER NEL MAPFILE UTILIZZANDO L'ORDINE RELATIVO TEMA-LAYERGROUP-LAYER. Sarebbe da sviluppare la funzione che permette all'utente di sceglierlo a livello di progetto
        //print_r($sqlParams);
        //echo "$sql\n\n";

        print_debug($sql, null, 'writemap');
                
        $stmt = $this->db->prepare($sql);
        $stmt->execute($sqlParams);
        $res = $stmt->fetchAll();

        if ($stmt->rowCount() == 0) {
            echo 'NO LAYERS';
            return;
        }

        $aLayer = $res[0];
        $this->projectName = $aLayer["project_name"];
        $this->projectSrid = $aLayer["project_srid"];
        $this->xCenter = $aLayer['xc'];
        $this->yCenter = $aLayer['yc'];

        if (!empty($this->languageId)) {
            // inizializzo l'oggetto i18n per le traduzioni
            $this->i18n = new GCi18n($aLayer["project_name"], $this->languageId);
        }

        //SCALA MASSIMA DEL PROGETTO
        $projectMaxScale = floatval($aLayer["max_extent_scale"]) ?: 100000000;
        $projectExtent = $this->_calculateExtentFromCenter($projectMaxScale, $this->projectSrid);

        $mapText = [];
        $mapSrid = [];
        $mapExtent = [];
        $symbolsList = [];
        $oFeature = new gcFeature($this->i18n);

        //mapproxy
        $this->mpxLayers = [];
        $this->mpxCaches = [];

        $this->_setMapProjections();
        $oFeature->srsParams = $this->srsParams;

        $mapName = "";
        if ($this->printMap) {
            $mapName = time() . '_print';
        }
        
        $defaultLayers = [];
        $mapTitle = [];
        $mapMaxScale = [];
        foreach ($res as $aLayer) {
            if ($this->target == 'layer') {
                $mapName = "{$aLayer["mapset_name"]}.{$aLayer["layer_name"]}";
            } else {
                $mapName = $aLayer["mapset_name"];
            }
            
            $layergroupName = NameReplace($aLayer["layergroup_name"]);
            $layerTreeGroup = $aLayer["tree_group"];
            $mapSrid[$mapName] = $aLayer["mapset_srid"];
            $mapTitle[$mapName] = $aLayer["mapset_title"];
            $mapExtent[$mapName] = $aLayer["mapset_extent"];
            $mapMaxScale[$mapName] = floatval($aLayer["mapset_maxscale"]) ? min(floatval($aLayer["mapset_maxscale"]), $projectMaxScale) : $projectMaxScale;

            $oFeature->initFeature($aLayer["layer_id"]);
                        
            $oFeatureData = $oFeature->getFeatureData();
            if ($aLayer['set_extent'] === 1 && empty($oFeatureData['data_extent'])) {
                if ($oFeatureData['data_srid'] !== $aLayer["mapset_srid"]) {
                    $sql = "SELECT st_xmin(foo.e) || ' ' || st_ymin(foo.e) || ' ' || st_xmax(foo.e) || ' ' || st_ymax(foo.e) FROM";
                    $sql .= "(SELECT ST_Extent(ST_Transform(ST_MakeEnvelope(:minx, :miny, :maxx, :maxy, :fromsrid), :tosrid::INTEGER)) as e) as foo";
                    $stmt = $this->db->prepare($sql);

                    $ext = explode(' ', $aLayer["mapset_extent"]);

                    $stmt->execute([
                        ':minx' => $ext[0],
                        ':miny' => $ext[1],
                        ':maxx' => $ext[2],
                        ':maxy' => $ext[3],
                        ':fromsrid' => $aLayer["mapset_srid"],
                        ':tosrid' => $oFeatureData['data_srid'],
                    ]);
                    $extent = $stmt->fetchColumn(0);
                } else {
                    $extent = $aLayer["mapset_extent"];
                }

                // use mapset extent if layer extent is not set
                // the layer extent is important to make wms layers work in some desktop gis clients
                $oFeatureData['data_extent'] = $extent;
                $oFeature->setFeatureData($oFeatureData);
            }

            // Force layer to be private if the mapset is private
            if (!empty($aLayer["mapset_private"]) && $aLayer["mapset_private"]) {
                $oFeature->setPrivate(true);
            }
        
            $layerText = $oFeature->getLayerText($layergroupName, $aLayer);
            if ($oFeature->isPrivate()) {
                array_push($this->layersWithAccessConstraints, $oFeature->getLayerName());
            }

            if (!empty($this->i18n)) {
                $aLayer = $this->i18n->translateRow($aLayer, 'layergroup', $aLayer['layergroup_id'], ['layergroup_title', 'layergroup_description']);
            }
            
            if ($layerText) {
                $mapText[$mapName][] = $layerText;
                if (!isset($symbolsList[$mapName])) {
                    $symbolsList[$mapName] = $oFeature->aSymbols;
                } else {
                    $symbolsList[$mapName] = array_merge($symbolsList[$mapName], $oFeature->aSymbols);
                }
                //SE IL LAYER E' DI TIPO TILERASTER AGGIUNGO IL CORRISPONDENTE LAYER TILEINDEX DI TIPO POLYGON
                if ($aLayer["layertype_id"] == 10) {
                    $mapText[$mapName][] = $oFeature->getTileIndexLayer();
                }
            }
            
            if (defined('TINYOWS_PATH') && $oFeature->isEditable()) {
                array_push($this->tinyOWSLayers, $oFeature->getTinyOWSLayerParams());
            }

            if (defined('MAPPROXY_PATH')) {
                if (!empty($this->i18n)) {
                    $languageId = $this->i18n->getLanguageId();
                    $mapName .= "_" . $languageId;
                }
                //DEFINIZIONE DEI LAYER PER MAPPROXY (COSTRUISCO UN LAYER WMS ANCHE PER I WMTS/TMS PER I TEST)
                //TODO: AGGIUNGERE LA GESTIONE DEI LAYER WMS PRESI DA SERVIZI ESTERNI
                if (empty($this->mpxLayers[$mapName])) {
                    $this->mpxLayers[$mapName] = [];
                }
                if (empty($this->mpxCaches[$mapName])) {
                    $this->mpxCaches[$mapName] = [];
                }
                if (empty($defaultLayers[$mapName])) {
                    $defaultLayers[$mapName] = [];
                }
                
                //CACHE PER I TEMI
                //print_array($aLayer);
                $cacheName = $aLayer['theme_name'] . '_cache';
                if (empty($this->mpxCaches[$mapName][$cacheName])) {
                    $this->mpxCaches[$mapName][$cacheName] = [
                        'grids' => array_keys($this->epsgList),
                        'cache' => $this->_getCacheType($mapName . '_' . $aLayer['theme_name']),
                        'layergroups' => [],
                        'theme_name' => $aLayer['theme_name'],
                        'theme_title' => $aLayer['theme_title'],
                    ];
                }
                array_push($this->mpxCaches[$mapName][$cacheName]['layergroups'], $aLayer['layergroup_name']);

                //LAYER ACCESI DI DEFAULT PER LA CACHE DEL MAPSET INTERO
                //$defaulMapsetLayers = array();
                if (!empty($aLayer["layer_name"])) {
                    if ($aLayer["owstype_id"] == LayerGroup::WMS_LAYER_TYPE) {
                        if (empty($this->mpxLayers[$mapName][$aLayer["theme_name"]])) {
                            $this->mpxLayers[$mapName][$aLayer["theme_name"]] = [
                                "name" => $aLayer["theme_name"],
                                "title" => $aLayer["theme_title"],
                                "layers" => [],
                            ];
                        }
                        if (empty($this->mpxLayers[$mapName][$aLayer["theme_name"]]["layers"][$aLayer["layergroup_name"]])) {
                            $this->mpxLayers[$mapName][$aLayer["theme_name"]]["layers"][$aLayer["layergroup_name"]] = [
                                "name" => $aLayer["layergroup_name"],
                                "title" => $aLayer["layergroup_title"],
                            ];
                        }
                        if ($aLayer["layergroup_single"] == 1) {
                            $this->mpxLayers[$mapName][$aLayer["theme_name"]]["layers"][$aLayer["layergroup_name"]]["sources"] = [
                                "mapserver_source:" . $aLayer["layergroup_name"],
                            ];
                        } else {
                            if (empty($this->mpxLayers[$mapName][$aLayer["theme_name"]]["layers"][$aLayer["layergroup_name"]]["layers"])) {
                                $this->mpxLayers[$mapName][$aLayer["theme_name"]]["layers"][$aLayer["layergroup_name"]]["layers"] = [];
                            }
                            array_push($this->mpxLayers[$mapName][$aLayer["theme_name"]]["layers"][$aLayer["layergroup_name"]]["layers"], [
                                "name" => $aLayer["layergroup_name"] . "." . $aLayer["layer_name"],
                                "title" => empty($aLayer["layer_title"]) ? $aLayer["layer_name"] : $aLayer["layer_title"],
                                "sources" => ["mapserver_source:" . $aLayer["layergroup_name"] . "." . $aLayer["layer_name"]],
                            ]);
                        }
                        if (!in_array($aLayer["layergroup_name"], $defaultLayers[$mapName]) && ($aLayer["isbaselayer"] == 0) && ($aLayer["layergroup_status"] == 1)) {
                            array_push($defaultLayers[$mapName], $aLayer["layergroup_name"]);
                        }
                    } elseif (in_array($aLayer["owstype_id"], [
                        LayerGroup::WMS_CACHE_LAYER_TYPE,
                        LayerGroup::WMTS_LAYER_TYPE,
                        LayerGroup::TMS_LAYER_TYPE,
                    ])) {
                        if (empty($this->mpxLayers[$mapName][$aLayer["theme_name"]])) {
                            $this->mpxLayers[$mapName][$aLayer["theme_name"]] = [
                                "name" => $aLayer["theme_name"],
                                "title" => $aLayer["theme_title"],
                                "layers" => [],
                            ];
                        }
                        if (empty($this->mpxLayers[$mapName][$aLayer["theme_name"]]["layers"][$aLayer["layergroup_name"]])) {
                            $this->mpxLayers[$mapName][$aLayer["theme_name"]]["layers"][$aLayer["layergroup_name"]] = [
                                "name" => $aLayer["layergroup_name"],
                                "title" => $aLayer["layergroup_title"],
                            ];
                        }
                        //echo $aLayer["layergroup_name"];
                        //$this->mpxLayers[$mapName][$aLayer["theme_name"]]["layers"][$aLayer["layergroup_name"]]["sources"] = array($aLayer["layergroup_name"]."_cache_output"); //PER LA RIPROIEZIONE MA SEMBRA TROPPO LENTO

                        $this->mpxLayers[$mapName][$aLayer["theme_name"]]["layers"][$aLayer["layergroup_name"]]["sources"] = [$aLayer["layergroup_name"] . "_cache"];
                        if (empty($this->mpxCaches[$mapName][$aLayer["layergroup_name"] . "_cache"])) {
                            $this->mpxCaches[$mapName][$aLayer["layergroup_name"] . "_cache"] = [
                                "sources" => [],
                                "format" => ($aLayer["isbaselayer"]) ? "image/jpeg" : "image/png",
                                "minimize_meta_requests" => true,
                                "request_format" => $aLayer["outputformat_mimetype"],
                                "cache" => $this->_getCacheType($mapName . '_' . $aLayer["theme_name"] . '.' . $aLayer["layergroup_name"]),
                                "grids" => array_keys($this->epsgList),
                                //'grids'=>array("epsg3857")                //PER LA RIPROIEZIONE MA SEMBRA TROPPO LENTO
                            ];
                        }
                        //SE NEL LAYERGROUP C'È UN LAYER DA USARE COME SOURCE NON NASCOSTO LO METTO
                     
                        if (strrpos($aLayer["layer_name"], "self-wms") === false && $aLayer["hidden"] != 1) {
                            $sourceLayers = $this->mpxCaches[$mapName][$aLayer["layergroup_name"] . "_cache"]["sources"];
                            if (count($sourceLayers) == 0) {
                                $sourceLayers = ["mapserver_source:" . $aLayer["layergroup_name"] . "." . $aLayer["layer_name"]];
                            } else {
                                $sourceLayers[0] = $sourceLayers[0] . "," . $aLayer["layergroup_name"] . "." . $aLayer["layer_name"];
                            }
                            $this->mpxCaches[$mapName][$aLayer["layergroup_name"] . "_cache"]["sources"] = $sourceLayers;
                        }

                        if (!in_array($aLayer["layergroup_name"], $defaultLayers[$mapName]) && ($aLayer["isbaselayer"] == 0) && ($aLayer["layergroup_status"] == 1)) {
                            array_push($defaultLayers[$mapName], $aLayer["layergroup_name"]);
                        }
                    } else {
                        //VEDO SE CI SONO DEI LIVELLI MAPSERVER DENTRO I LAYERGROUP DEI SERVIZI WEB
                        if (empty($this->mpxLayers[$mapName][$aLayer["theme_name"]])) {
                            $this->mpxLayers[$mapName][$aLayer["theme_name"]] = [
                                "name" => $aLayer["theme_name"],
                                "title" => $aLayer["theme_title"],
                                "layers" => [],
                            ];
                        }
                        if (empty($this->mpxLayers[$mapName][$aLayer["theme_name"]]["layers"][$aLayer["layergroup_name"]])) {
                            $this->mpxLayers[$mapName][$aLayer["theme_name"]]["layers"][$aLayer["layergroup_name"]] = [
                                "name" => $aLayer["layergroup_name"],
                                "title" => $aLayer["layergroup_title"],
                            ];
                        }
                        if (empty($this->mpxLayers[$mapName][$aLayer["theme_name"]]["layers"][$aLayer["layergroup_name"]]["layers"])) {
                            $this->mpxLayers[$mapName][$aLayer["theme_name"]]["layers"][$aLayer["layergroup_name"]]["layers"] = [];
                        }
                        
                        if ($aLayer["hidden"] != 1) {
                            array_push($this->mpxLayers[$mapName][$aLayer["theme_name"]]["layers"][$aLayer["layergroup_name"]]["layers"], [
                                "name" => $aLayer["layergroup_name"] . "." . $aLayer["layer_name"],
                                "title" => empty($aLayer["layer_title"]) ? $aLayer["layer_name"] : $aLayer["layer_title"],
                                "sources" => ["mapserver_source:" . $aLayer["layergroup_name"]],
                            ]);
                        }
                    }
                }
            }
        }
        foreach ($mapText as $mapName => $mapContent) {
            $this->layerText = implode("\n", $mapContent);
            $this->mapsetSrid = $mapSrid[$mapName];
            $this->mapsetTitle = $mapTitle[$mapName];

            $mapsetMaxScale = $mapMaxScale[$mapName];
            $this->mapsetExtent = $projectExtent;

            //non ho fissato un restricted extent per il mapset, quindi prendo l'extent in funzione della scala massima
            if (empty($mapExtent[$mapName])) {
                //EXTENT DEL MAPSET LO RICALCOLO SE NON POSSO USARE QUELLO DEL PROGETTO
                if (($mapSrid[$mapName] != $this->projectSrid) || ($mapMaxScale[$mapName] != $projectMaxScale)) {
                    $this->mapsetExtent = $this->_calculateExtentFromCenter($mapsetMaxScale, $this->mapsetSrid);
                }
            } else {
                $v = preg_split('/[\s]+/', $mapExtent[$mapName]);
                for ($i = 0; $i < count($v); $i++) {
                    $v[$i] = round(floatval($v[$i]), 8);
                }
                $this->mapsetExtent = $v;
            }

            if ($symbolsList[$mapName]) {
                $this->layerText .= $this->_getSymbolText($symbolsList[$mapName]);
            }
            $this->writeFile($mapName);
            
            //NON GENERO I FILE YAML TEMPORANEI PER MAPPROXY
            if (defined('MAPPROXY_PATH') && ($this->target == 'public')) {
                //NORMALIZZO L'ARRAY DEI LIVELLI
                foreach ($this->mpxLayers[$mapName] as $th => $grp) {
                    ksort($this->mpxLayers[$mapName][$th]["layers"]);
                    $this->mpxLayers[$mapName][$th]["layers"] = array_values($this->mpxLayers[$mapName][$th]["layers"]);
                }
                ksort($this->mpxLayers[$mapName]);
                              
                $layersToAdd = [];
                
                //popolo il source con i nomi dei layergroups e aggiungo le caches di output
                if ($this->mpxCaches[$mapName]) {
                    foreach ($this->mpxCaches[$mapName] as $cacheName => &$cache) {
                        if (!empty($cache['layergroups'])) {
                            $cache['sources'] = ['mapserver_source:' . implode(',', array_unique($cache['layergroups']))];
                            unset($cache['layergroups']);
                            
                            $layersToAdd[$cache['theme_name'] . '_tiles'] = [
                                'name' => $cache['theme_name'] . '_tiles',
                                'title' => $cache['theme_title'],
                                'sources' => [$cacheName],
                            ];
                            unset($cache['theme_name'], $cache['theme_title']);
                        };
                    }
                    unset($cache);
                }
                
                foreach ($layersToAdd as $name => $layer) {
                    $this->mpxLayers[$mapName][$name] = $layer;
                }

                //AGGIUNGO IL LAYER PER LA NAVIGAZIONE VELOCE
                $this->mpxCaches[$mapName][$mapName . "_cache"] = [
                    //'sources'=>array('mapserver_source:'.implode(",", $defaultLayers[$mapName])), //prendo dalle altre cache
                    'sources' => array_keys($this->mpxCaches[$mapName]),
                    'minimize_meta_requests' => true,
                    //'cache'=>$this->_getCacheType($mapName), //non serve duplicare la cache
                    'disable_storage' => true,
                    'grids' => array_keys($this->epsgList),
                    //'grids'=>array("epsg3857")//PER LA RIPROIEZIONE MA SEMBRA TROPPO LENTO
                ];
                $this->mpxLayers[$mapName][$mapName . "_tiles"] = [
                    'name' => $mapName . "_tiles",
                    'title' => $mapName . "_tiles",
                    'sources' => [$mapName . "_cache"],
                ];

                //PER LA RIPROIEZIONE MA SEMBRA TROPPO LENTO
                /*              foreach($this->mpxCaches[$mapName] as $cacheName => $cache) {
                                    $this->mpxCaches[$mapName][$cacheName."_output"] = array(
                                        'sources'=>array($cacheName),
                                        'disable_storage'=>true,
                                        'grids'=>array_keys($this->epsgList)
                                    );
                                }
                */
                //$this->_writeMapProxyConfig($mpxLayers,$this->mpxCaches);
                $this->_writeMapProxyConfig($mapName);
                $this->_writeMapProxySeed($mapName);
            }
        }
        //echo "[mapname=$mapName]\n";
        return $mapName;
    }
    
    private function writeFile(&$mapName)
    {
        $projectName = $this->projectName;
        $mapFileName = $mapName;
        if (!empty($this->i18n)) {
            $mapFileName .= '_' . $this->i18n->getLanguageId();
        }
        $fontList = (defined('FONT_LIST')) ? FONT_LIST : 'fonts';
        $projLib = (defined('PROJ_LIB')) ? "CONFIG 'PROJ_LIB' '" . PROJ_LIB . "'" : '';
        $configDebugfile = '';
        $debugLevel = '';
        if (defined('DEBUG') && DEBUG && defined('DEBUG_DIR') && DEBUG_DIR) {
            $configDebugfile = "CONFIG 'MS_ERRORFILE' '" . DEBUG_DIR . basename($mapFileName) . ".debug'";
            $debugLevel = "DEBUG 5";
        }
        $outputFormat = $this->getOutputFormats();
        $mapfileMetadata = $this->getMapsetMetadata($mapName);
        $mapfileLegend = $this->getLegendSettings();
        
        $imgPath = "IMAGEPATH \"" . IMAGE_PATH . "\"";
        $imgUrl = "IMAGEURL \"" . IMAGE_URL . "\"";
        $imgResolution = "RESOLUTION " . MAP_DPI;
        $size = TILE_SIZE . " " . TILE_SIZE;

        $wms_mime_type = "\t\"wms_feature_info_mime_type\"  \"text/html, text/xml\"";
        $ows_title = "\t\"ows_title\"\t\"" . $mapName . "\"";
        $project_name = "\t\"project_name\"\t\"" . $projectName . "\"";
        $ows_wfs_encoding = $this->_getEncoding();
        $ows_abstract = ""; //TODO: ripristinare aggiungendo descrizione a progetto
        $wfs_namespace_prefix = "\t\"wfs_namespace_prefix\"\t\"feature\"";//valore di default in OL
        $wfs_namespace_uri = "\t\"wfs_namespace_uri\"\t\"http://www.mapserver.org/\"";
        $ows_srs = "\t\"wms_srs\"\t\"" . implode(" ", array_values($this->epsgList)) . "\"";
        $ows_accessConstraints = '';
        if (!empty($this->layersWithAccessConstraints)) {
            $ows_accessConstraints = "\t\"ows_accessconstraints\"\t\"Layers " . implode(', ', $this->layersWithAccessConstraints) . " need authentication\"";
        }
        
        $owsUrl = null;
        if (defined('GISCLIENT_OWS_URL')) {
            $owsUrl = rtrim(GISCLIENT_OWS_URL, '?&');

            if (false === ($owsUrlQueryPart = parse_url($owsUrl, PHP_URL_QUERY))) {
                throw new Exception("Could not parse '" . GISCLIENT_OWS_URL . "' as string");
            }
            if (!empty($owsUrlQueryPart)) {
                $sep = '&';
            } else {
                $sep = '?';
            }
            if (in_array($this->target, ['tmp', 'layer'])) {
                $owsUrl .= "{$sep}project={$this->projectName}&map={$this->target}.{$mapFileName}";
            } else {
                $owsUrl .= $sep . 'project=' . $this->projectName . '&map=' . $mapFileName;
            }

            /*if (!empty($this->i18n)) {
                $owsUrl .= '&lang=' . $this->i18n->getLanguageId();
            }*/
        }

        $wms_onlineresource = '';
        $wfs_onlineresource = '';
        if (!empty($owsUrl)) {
            $wms_onlineresource = "\t" . '"wms_onlineresource" "' . $owsUrl . '"';
            $wfs_onlineresource = "\t" . '"wfs_onlineresource" "' . $owsUrl . '"';
        }
        
        $layerText = $this->layerText;
        $mapProjection = "\t\"init=epsg:" . $this->mapsetSrid . "\"";
        if (!empty($this->srsParams[$this->mapsetSrid])) {
            $mapProjection .= "\n\t\"+towgs84=" . $this->srsParams[$this->mapsetSrid] . "\"";
        }
        $mapsetExtent = "EXTENT " . implode(" ", $this->mapsetExtent);

        if (defined('MAPFILE_MAX_SIZE')) {
            $maxSize = MAPFILE_MAX_SIZE;
        } else {
            $maxSize = '4096';
        }
        $fontList = ROOT_PATH . 'fonts/' . $fontList . '.list';
        
        $fileContent = "
MAP
NAME \"$mapName\"
SIZE $size  
MAXSIZE $maxSize
$imgResolution
FONTSET $fontList
$projLib
WEB
    METADATA
        # for mapserver 6.0
        \"wms_enable_request\" \"*\"
        \"ows_enable_request\" \"*\"
        \"wfs_getfeature_formatlist\" \"GEOJSON\"
    $project_name
    $ows_title
    $ows_abstract
    $ows_wfs_encoding
    $wms_onlineresource
    $wfs_onlineresource
    $wms_mime_type
    $wfs_namespace_prefix
    $wfs_namespace_uri
    $ows_srs
    $ows_accessConstraints
    $mapfileMetadata
    END
    $imgPath
    $imgUrl 
END 
PROJECTION
$mapProjection
END
$mapsetExtent
$layerText
$mapfileLegend
$outputFormat
END #MAP";

        if (!is_dir(ROOT_PATH)) {
            $errorMsg = ROOT_PATH . " is not a directory";
            GCError::register($errorMsg);
            return;
        }
        
        if ($this->printMap) {
            $mapfileDir = ROOT_PATH . "map/tmp/";
            if (!is_dir($mapfileDir)) {
                $rv = mkdir($mapfileDir, 0777, true);
                if ($rv === false) {
                    $errorMsg = "Could not create directory $mapfileDir";
                    GCError::register($errorMsg);
                    return;
                }
            }
            $mapFilePath = $mapfileDir . $mapName . ".map";
        } else {
            $mapfileDir = ROOT_PATH . 'map/';
            
            if ($this->target == 'tmp') {
                $mapName = 'tmp.' . $mapFileName;
            } elseif ($this->target == 'layer') {
                $mapName = 'layer.' . $mapFileName;
            } else {
                $mapName = $mapFileName;
            }
            $projectDir = $mapfileDir . $projectName . '/';
            if (!is_dir($projectDir)) {
                $rv = mkdir($projectDir, 0777, true);
                if ($rv === false) {
                    $errorMsg = "Could not create directory $projectDir";
                    GCError::register($errorMsg);
                    return;
                }
            }
            $this->_writeTemplateWms($projectDir);
            
            $mapFilePath = $projectDir . $mapFileName . ".map";
        }
        if (false === ($f = fopen($mapFilePath, "w"))) {
            $errorMsg = "Could not open $mapFilePath for writing";
            GCError::register($errorMsg);
            return;
        }
        if (false === (fwrite($f, $fileContent))) {
            $errorMsg = "Could not write to $mapFilePath";
            GCError::register($errorMsg);
            return;
        }
        fclose($f);
        
        if (!realpath($fontList)) {
            $errorMsg = sprintf("The fontset '%s' does not exists", $fontList);
            GCError::register($errorMsg);
            return;
        }

        if (!$this->printMap && empty($this->i18n) && !empty($this->tinyOWSLayers)) {
            foreach ($this->tinyOWSLayers as $layer) {
                $towsOnlineResource = TINYOWS_ONLINE_RESOURCE . $projectName . '/' . $layer['feature'] . '/?';
                $fileContent = '<tinyows online_resource="' . $towsOnlineResource . '" schema_dir="' . TINYOWS_SCHEMA_DIR . '" check_schema="0" check_valid_geom="1" meter_precision="7" expose_pk="1" log_level="7"><pg host="' . DB_HOST . '" user="' . DB_USER . '" password="' . DB_PWD . '" dbname="' . $layer['database'] . '" port="' . DB_PORT . '"/><metadata name="TinyOWS Server" title="TinyOWS Server" /><contact name="Admin" site="http://gisclient.net" email="admin@gisclient.net" />';
                $fileContent .= '<layer retrievable="1" writable="1" ns_prefix="feature" ns_uri="http://www.tinyows.org/" schema="' . $layer['schema'] . '" name="' . $layer['name'] . '" title="' . $layer['title'] . '" />';
                $fileContent .= '</tinyows>';
                
                $tinyOwsConfigFile = $projectDir . '/' . $layer['feature'] . '.xml';
                if (false === file_put_contents($tinyOwsConfigFile, $fileContent)) {
                    $errorMsg = "Could not write to $tinyOwsConfigFile";
                    GCError::register($errorMsg);
                    return;
                }
            }
        }
    
        //test sintassi mapfile
        ms_ResetErrorList();
        try {
            @ms_newMapObjFromString(file_get_contents($mapFilePath));
        } catch (Exception $e) {
            $error = ms_GetErrorObj();
            if ($error->code != MS_NOERR) {
                while (is_object($error) && $error->code != MS_NOERR) {
                    $errorMsg = "MAPFILE ERROR $mapFileName<br>" . sprintf("Error in %s: %s<br>", $error->routine, $error->message);
                    GCError::register($errorMsg);
                    $error = $error->next();
                }
                return;
            }
            return;
        }
    }
    
    public function _getCacheType($fileName)
    {
        $ret = [
            'type' => MAPPROXY_CACHE_TYPE,
        ];
        if (MAPPROXY_CACHE_TYPE == 'mbtiles') {
            $ret["filename"] = $fileName . '.mbtiles';
        }
        return $ret;
    }

    public function _getPrintFormat()
    {
        $formatText = "
OUTPUTFORMAT
    NAME \"aggpng24\"
    DRIVER \"AGG/PNG\"
    MIMETYPE \"image/png\"
    IMAGEMODE RGB
    EXTENSION \"png\"   
    FORMATOPTION \"INTERLACE=OFF\"
    TRANSPARENT OFF
END";
        return $formatText;
    }
    
    public function _isDriverSupported($driverName)
    {
        $mapserverSupport = ms_GetVersion();
        
        [$driver, $format] = explode('/', $driverName);

        if ($driver == 'OGR') {
            if (preg_match_all("/INPUT=([A-Z_]+)/", $mapserverSupport, $supports)) {
                if (in_array($driver, $supports[1])) {
                    return true;
                }
            }
        }

        
        // check on support
        if (preg_match_all("/SUPPORTS=([A-Z_]+)/", $mapserverSupport, $supports)) {
            if (!in_array($driver, $supports[1])) {
                return false;
            }
        }
        
        // check on output
        if (preg_match_all("/OUTPUT=([A-Z]+)/", $mapserverSupport, $outputs)) {
            if (!in_array($format, $outputs[1])) {
                return false;
            }
        }
        
        return true;
    }
    
    private function getOutputFormats()
    {
        $formatText = '';
        $sql = "select distinct e_outputformat.* from " . DB_SCHEMA . ".e_outputformat order by outputformat_name;";
        $stmt = $this->db->prepare($sql);
        $stmt->execute();
        // print_debug($sql);
        $numResults = $stmt->rowCount();
        if ($numResults > 0) {
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                // ignore outputformat  with unsupported driver
                if (!$this->_isDriverSupported($row["outputformat_driver"])) {
                    continue;
                }
                $formatText .= "OUTPUTFORMAT\n";
                $formatText .= "    NAME \"" . $row["outputformat_name"] . "\"\n";
                $formatText .= "    DRIVER \"" . $row["outputformat_driver"] . "\"\n";
                $formatText .= "    MIMETYPE \"" . $row["outputformat_mimetype"] . "\"\n";
                if ($row["outputformat_imagemode"] !== 'JSON') {
                    $formatText .= "    IMAGEMODE \"" . $row["outputformat_imagemode"] . "\"\n";
                }
                $formatText .= "    EXTENSION \"" . $row["outputformat_extension"] . "\"\n";
                $formatText .= "    FORMATOPTION \"INTERLACE=OFF\"\n";
                if ($row["outputformat_option"]) {
                    $formatText .= $row["outputformat_option"];
                }
                $formatText .= "\nEND\n";
            }
        } else {
            $formatText = file_get_contents(ROOT_PATH . "config/mapfile.outputformats.inc");
        }
        return $formatText;
    }
    
    public function _getEncoding()
    {
        $ows_wfs_encoding = '';
        $sql = "select charset_encodings_name 
            from " . DB_SCHEMA . ".e_charset_encodings INNER JOIN " . DB_SCHEMA . ".project on e_charset_encodings.charset_encodings_id=project.charset_encodings_id 
            where project_name=:projectName";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':projectName' => $this->projectName,
        ]);
        $res = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!empty($res)) {
            $ows_wfs_encoding = "\t\"wfs_encoding\"\t\"" . $res['charset_encodings_name'] . "\"\n" .
                "\t\t\"wms_encoding\"\t\"" . $res['charset_encodings_name'] . "\"\n";
        }
        return $ows_wfs_encoding;
    }

    private function getMapsetMetadata($mapName)
    {
        $sql = "select metadata "
            . "from " . DB_SCHEMA . ".mapset "
            . "where mapset_name=:mapName";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':mapName' => $mapName,
        ]);
        $res = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!empty($res)) {
            return $res['metadata'];
        } else {
            return '';
        }
    }
    
    private function getLegendSettings()
    {
        // default font
        $legendFont = 'verdana';
        
        // get project font if assigned
        $sql = "SELECT imagelabel_font,icon_w,icon_h,legend_font_size FROM " . DB_SCHEMA . ".project WHERE project_name = ?;";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$this->projectName]);

        $numResults = $stmt->rowCount();
        $iconW = 20; // default icon width
        $iconH = 10; // default icon height
        $fontSize = 10; // default font size
        if ($numResults > 0) {
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (trim($row['imagelabel_font']) != '') {
                $legendFont = $row['imagelabel_font'];
            }
            $iconW = $row['icon_w'] ?: 20;
            $iconH = $row['icon_h'] ?: 10;
            $fontSize = $row['legend_font_size'] ?: 10;
        }
        
        // mapfile snippet
        $formatText = "LEGEND\n" .
                      "    STATUS ON\n" .
                      "    KEYSIZE " . $iconW . " " . $iconH . "\n" .
                      "    KEYSPACING 5 10\n" .
                      "    LABEL\n" .
                      "       TYPE TRUETYPE\n" .
                      "       FONT '{$legendFont}'\n" .
                      "       SIZE " . $fontSize . "\n" .
                      "       COLOR 0 0 0\n" .
                      "    END\n" .
                      "END\n";
        
        return $formatText;
    }
    

    public function _getSymbolText($aSymbols)
    {
        $_in = GCApp::prepareInStatement($aSymbols);
        $sqlParams = $_in['parameters'];
        $inQuery = $_in['inQuery'];

        $sql = "select * from " . DB_SCHEMA . ".symbol
                    where symbol_name in (" . $inQuery . ") order by symbol_name;";
                    
        $stmt = $this->db->prepare($sql);
        $stmt->execute($sqlParams);
        $res = $stmt->fetchAll();

        $smbText = [];
        for ($i = 0; $i < count($res); $i++) {
            $smbText[] = "SYMBOL";
            $smbText[] = "\tNAME \"" . $res[$i]["symbol_name"] . "\"";
            if ($res[$i]["symbol_type"]) {
                $smbText[] = "\tTYPE " . $res[$i]["symbol_type"];
            }
            if ($res[$i]["font_name"]) {
                $smbText[] = "\tFONT \"" . $res[$i]["font_name"] . "\"";
            }
            //if($res[$i]["ascii_code"]) $smbText[]="\tCHARACTER \"&#".$res[$i]["ascii_code"].";\"";//IN MAPSERVER 5.0 SEMBRA DARE PROBLEMI
            if ($res[$i]["ascii_code"]) {
                if ($res[$i]["ascii_code"] == 34) {
                    $smbText[] = "\tCHARACTER '" . chr($res[$i]["ascii_code"]) . "'";
                } elseif ($res[$i]["ascii_code"] == 92) {
                    $smbText[] = "\tCHARACTER '" . chr($res[$i]["ascii_code"]) . chr($res[$i]["ascii_code"]) . "'";
                } else {
                    $smbText[] = "\tCHARACTER \"" . chr($res[$i]["ascii_code"]) . "\"";
                }
            }
            if ($res[$i]["filled"]) {
                $smbText[] = "\tFILLED TRUE";
            }
            if ($res[$i]["points"]) {
                $smbText[] = "\tPOINTS " . $res[$i]["points"] . " END";
            }
            if ($res[$i]["image"]) {
                $smbText[] = "\tIMAGE \"" . $res[$i]["image"] . "\"";
            }
            if ($res[$i]["symbol_def"]) {
                $smbText[] = $res[$i]["symbol_def"];
            }
            $smbText[] = "END";
        }
        $txt = "\n###### SYMBOLS #######\n";
        $txt .= implode("\n", $smbText);
        return $txt;
    }

    public function _calculateExtentFromCenter($maxScale, $srid)
    {
        $sql = "SELECT " .
        "st_x(st_transform(st_geometryfromtext('POINT(" . $this->xCenter . " " . $this->yCenter . ")'," . $this->projectSrid . ")," . $srid . ")) as xc, " .
        "st_y(st_transform(st_geometryfromtext('POINT(" . $this->xCenter . " " . $this->yCenter . ")'," . $this->projectSrid . ")," . $srid . ")) as yc, " .
        "CASE WHEN proj4text like '%+units=m%' then 'm' " .
        "WHEN proj4text LIKE '%+units=ft%' OR proj4text LIKE '%+units=us-ft%' THEN 'ft' " .
        "WHEN proj4text LIKE '%+proj=longlat%' THEN 'dd' ELSE 'm' END AS um " .
        "FROM spatial_ref_sys WHERE srid=:srid;";

        $stmt = $this->db->prepare($sql);

        $stmt->execute([
            ':srid' => $srid,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $x = $row["xc"];
        $y = $row["yc"];
        $factor = GCAuthor::$aInchesPerUnit[$row["um"]];
        $precision = $row["um"] == "dd" ? 6 : 2;
        $maxResolution = $maxScale / (MAP_DPI * $factor);
        $extent = $maxResolution * TILE_SIZE * 4; //4 tiles??

        return [
            0 => round($x - $extent, $precision),
            1 => round($y - $extent, $precision),
            2 => round($x + $extent, $precision),
            3 => round($y + $extent, $precision),
        ];
    }

    public function _setMapProjections()
    {
        $epsgList = [];
        //COSTRUISCO UNA LISTA DI PARAMETRI PER OGNI SRID CONTENUTO NEL PROGETTO PER EVITARE DI CALCOLARLI PER OGNI LAYER
        $sql = "SELECT DISTINCT srid, projparam FROM " . DB_SCHEMA . ".layer
            INNER JOIN " . DB_SCHEMA . ".catalog USING(catalog_id)
            INNER JOIN " . DB_SCHEMA . ".project_srs using(project_name)
            WHERE project_name = ? ORDER BY srid;";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$this->projectName]);

        //GENERO LA LISTA DEGLI EXTENT PER I SISTEMI DI RIFERIMENTO
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $this->srsParams[$row["srid"]] = $row["projparam"];
            $srs = "epsg" . $row["srid"];
            $epsgList[$srs] = "EPSG:" . $row["srid"];
        }

        //ELENCO DEI SISTEMI DI RIFERIMENTO NEI QUALI SI ESPONE IL SERVIZIO:(GRIDS)
        //DEFAULT WEB MERCATOR
        /*$epsgList = array("EPSG:3857");
        $gridList = array(
            "epsg3857" => array(
                'base'=>'GLOBAL_WEBMERCATOR',
                'srs'=>'EPSG:3857',
                'num_levels'=>MAPPROXY_GRIDS_NUMLEVELS
            )
        );*/

        $this->epsgList = $epsgList;
    }

    private function _getMapproxyGrids($mapName)
    {
        $sql = "SELECT srid," .
        "st_x(st_transform(st_geometryfromtext('POINT(" . $this->xCenter . " " . $this->yCenter . ")'," . $this->projectSrid . "),srid)) as xc, " .
        "st_y(st_transform(st_geometryfromtext('POINT(" . $this->xCenter . " " . $this->yCenter . ")'," . $this->projectSrid . "),srid)) as yc, " .
        "CASE WHEN proj4text like '%+units=m%' then 'm' " .
        "WHEN proj4text LIKE '%+units=ft%' OR proj4text LIKE '%+units=us-ft%' THEN 'ft' " .
        "WHEN proj4text LIKE '%+proj=longlat%' THEN 'dd' ELSE 'm' END AS um " .
        "FROM " . DB_SCHEMA . ".project_srs inner join spatial_ref_sys using(srid) WHERE  project_name = ? ORDER BY srid;";
        $stmt = $this->db->prepare($sql);

        $stmt->execute([$this->projectName]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $tmpList = [];
        foreach ($rows as $row) {
            $srs = "epsg" . $row["srid"];
            $tmpList[$srs] = [
                'um' => $row["um"],
                'xc' => $row["xc"],
                'yc' => $row["yc"],
            ];
        };


        $grids = [];
        foreach ($this->epsgList as $key => $srs) {
            $grids[$key] = [
                "srs" => $srs,
            ];
            $grids[$key]["res"] = [];
            $convFact = GCAuthor::$aInchesPerUnit[$tmpList[$key]["um"]] * MAP_DPI;
            $precision = $tmpList[$key]["um"] == "dd" ? 10 : 2;

            $sql = "SELECT mapset_scales FROM " . DB_SCHEMA . ".mapset WHERE mapset_name=?";
            $stmt = $this->db->prepare($sql);
            $stmt->execute([$mapName]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($row['mapset_scales'] != '') {
                $scaleList = explode(',', $row['mapset_scales']);
            } elseif (defined('SCALE')) {
                $scaleList = explode(',', SCALE);
            } else {
                $scaleList = GCAuthor::$defaultScaleList;
            }

            foreach ($scaleList as $scaleValue) {
                $grids[$key]["res"][] = round((float)$scaleValue / $convFact, 10);
            }

            if ($this->mapsetExtent) { //force grid to map extent
                $grids[$key]["bbox"] = $this->mapsetExtent;
                $grids[$key]["bbox_srs"] = 'EPSG:' . $this->mapsetSrid;
            } else {
                $aExtent = [];
                $extent = round($grids[$key]["res"][0] * TILE_SIZE);
                //echo $extent;return;
                $aExtent[0] = round((float)($tmpList[$key]["xc"] - $extent), $precision);
                $aExtent[1] = round((float)($tmpList[$key]["yc"] - $extent), $precision);
                $aExtent[2] = round((float)($tmpList[$key]["xc"] + $extent), $precision);
                $aExtent[3] = round((float)($tmpList[$key]["yc"] + $extent), $precision);
                $grids[$key]["bbox"] = $aExtent;
                $grids[$key]["bbox_srs"] = $srs;
            }
        }

        return $grids;
    }

    public function _writeMapProxyConfig($mapName)
    {
        $config = [
            'services' => [
                'tms' => [
                    'use_grid_names' => false,
                    'origin' => 'nw',
                ],
                'kml' => [
                    'use_grid_names' => false,
                ],
                'wmts' => [
                    'restful' => true,
                    'kvp' => true,
                ],
                'wms' => [
                    'srs' => array_values($this->epsgList),
                    'md' => [
                        'title' => $this->mapsetTitle,
                        'abstract' => $this->mapsetTitle,
                        'online_resource' => GISCLIENT_OWS_URL . "?project=" . $this->projectName . "&amp;map=" . $mapName,
                        'contact' => [
                            //ma serve sta roba?!?!
                            'person' => 'Roberto',
                        ],
                        'access_constraints' => 'None',
                        'fees' => 'None',
                    ],
                ],
            ],
            'sources' => [
                'mapserver_wms_source' => [
                    'type' => 'wms',
                    'supported_srs' => array_values($this->epsgList),
                    'req' => [
                        'url' => MAPSERVER_URL,
                        'map' => ROOT_PATH . 'map/' . $this->projectName . "/" . $mapName . ".map",
                        'format' => 'image/png',
                        'transparent' => true,
                        'exceptions' => 'inimage',
                    ],
                    'coverage' => [
                        'bbox' => $this->mapsetExtent,
                        'srs' => 'EPSG:' . $this->mapsetSrid,
                    ],
                    'image' => [
                        'transparent_color' => '#ffffff',
                        'transparent_color_tolerance' => 0,
                    ],
                ],
                'mapserver_source' => [
                    'type' => 'mapserver',
                    'req' => [
                        'transparent' => true,
                        'map' => ROOT_PATH . 'map/' . $this->projectName . "/" . $mapName . ".map",
                        'exceptions' => 'inimage',
                    ],
                    'coverage' => [
                        'bbox' => $this->mapsetExtent,
                        'srs' => 'EPSG:' . $this->mapsetSrid,
                    ],
                    'image' => [
                        'transparent_color' => '#ffffff',
                        'transparent_color_tolerance' => 0,
                    ],
                    'mapserver' => [
                        'binary' => MAPSERVER_BINARY_PATH,
                        'working_dir' => ROOT_PATH . 'map/' . $this->projectName,
                    ],

                ],
            ],
            'globals' => [
                'srs' => [
                    'proj_data_dir' => PROJ_LIB,
                ],
                'cache' => [
                    'base_dir' => MAPPROXY_CACHE_PATH . $this->projectName . '/',
                    'lock_dir' => MAPPROXY_CACHE_PATH . 'locks/',
                    'tile_lock_dir' => MAPPROXY_CACHE_PATH . 'tile_locks/',
                ],
            ],
        ];

        if (defined('MAPPROXY_DEMO') && MAPPROXY_DEMO) {
            $config["services"]["demo"] = null;
        }
        if (count($this->epsgList) > 0) {
            $config["grids"] = $this->_getMapproxyGrids($mapName);
        }
        if ($this->mpxCaches && count($this->mpxCaches[$mapName]) > 0) {
            $config["caches"] = $this->mpxCaches[$mapName];
        }
        if ($this->mpxLayers) {
            $config["layers"] = array_values($this->mpxLayers[$mapName]);
        }

        
        //if(!is_dir(MAPPROXY_FILES)) mkdir(MAPPROXY_FILES);
        //if(!is_dir(ROOT_PATH.'mapproxy/'.$this->projectName)) mkdir(ROOT_PATH.'mapproxy/'.$this->projectName);

        //Verifica esistenza cartella dei tiles
        if (!is_dir(TILES_CACHE)) {
            mkdir(TILES_CACHE);
        }
        if (!is_dir(TILES_CACHE . $this->projectName)) {
            mkdir(TILES_CACHE . $this->projectName);
        }
        
        //$content = yaml_emit($config,YAML_UTF8_ENCODING);

        $content = Yaml::dump($config, 5, 1);

        //file_put_contents(MAPPROXY_FILES.$mapName.'.yaml', $content);
        //AGGIUNGO I LIVELLI WMS (che non hanno layer definiti nella tabella layer)


        $mapfileDir = ROOT_PATH . 'map/';
        $projectDir = $mapfileDir . $this->projectName . '/';
        file_put_contents($projectDir . $mapName . '.yaml', $content);

        //CREO IL FILE DI CONFIGURAZIONE SE NON ESISTE
        $wsgiConfigFile = $mapfileDir . $this->projectName . ".wsgi";
        if (!file_exists($wsgiConfigFile)) {
            $content = "activate_this = '" . MAPPROXY_PATH . "bin/activate_this.py'\n";
            $content .= "execfile(activate_this, dict(__file__=activate_this))\n";
            $content .= "from mapproxy.multiapp import make_wsgi_app\n";
            $content .= "application = make_wsgi_app('" . $projectDir . "', allow_listing=True)";
            file_put_contents($wsgiConfigFile, $content);
        }
    }

    private function _writeMapProxySeed($mapName)
    {
        $caches = array_filter($this->mpxCaches[$mapName], fn ($cache) => !(isset($cache['disable_storage']) && $cache['disable_storage']));

        $config = [
            'seeds' => [
                'offline' => [
                    'caches' => array_keys($caches),
                ],
            ],
        ];

        foreach ($caches as $cache => $value) {
            $config['seeds'][$mapName . '_' . basename($cache, '_cache')] = [
                'caches' => [$cache],
            ];
        }

        $content = Yaml::dump($config, 5, 1);

        $mapfileDir = ROOT_PATH . 'map/';
        $projectDir = $mapfileDir . $this->projectName . '/';
        file_put_contents($projectDir . $mapName . '.seed.yaml', $content);
    }
    
    public function _writeTemplateWms($projectDir)
    {
        $templateDir = $projectDir . 'template_wms/';
        if (!file_exists($templateDir)) {
            $r = mkdir($templateDir);

            if ($r === false) {
                $errorMsg = "Could not create $templateDir";
                GCError::register($errorMsg);
                return;
            }
        }

        $languageId = '';
        if (!empty($this->i18n)) {
            $languageId = '_' . $this->i18n->getLanguageId();
        }

        // I template venivano cancellati in blocco e riscritti identici a ogni
        // chiamata. Su volumi di rete ogni file costa millisecondi, quindi qui
        // si censisce cosa esiste, si scrive solo cio' che cambia e si cancella
        // alla fine solo cio' che e' rimasto orfano. Lo stato finale della
        // directory e' identico a prima.
        $existingFiles = [];
        foreach (glob($templateDir . '*' . $languageId . '.html') as $filename) {
            $existingFiles[$filename] = true;
        }
        $wantedFiles = [];

        if (!file_exists($templateDir . 'header' . $languageId . '.html')) {
            $data = <<<EOF
<!-- MapServer Template -->
<!DOCTYPE HTML PUBLIC "-//W3C//DTD HTML 4.01 Transitional//EN" "http://www.w3.org/TR/html4/transitional.dtd">
<html>
    <head>
        <!-- enforce the client to display result html as UTF-8 encoding -->  
        <meta http-equiv="content-type" content="text/html; charset=UTF-8"></meta>
        <style type="text/css">
            table, th, td {
                border:1px solid #e5e5e5;
                border-collapse:collapse;
                font-family: verdana;          
                font-size: 80%;            
                color: #333333
            }
            th, td {
                vertical-align: top;
                text-align: center;
            }          
            th {
                background-color: #E8E7D7
            }
            caption {
                border:1px solid #e5e5e5;
                border-collapse:collapse;
                font-family: verdana;          
                font-weight: bold;
                font-size: 80%;      
                text-align: left;      
                color: #333333;        
            }
        </style>
        <title>GetFeatureInfo Response</title>
    </head>   
    <body>
EOF;
            $r = file_put_contents($templateDir . 'header' . $languageId . '.html', $data);

            if ($r === false) {
                $errorMsg = "Could not open $templateDir for writing";
                GCError::register($errorMsg);
                return;
            }
        }
        $wantedFiles[$templateDir . 'header' . $languageId . '.html'] = true;

        if (!file_exists($templateDir . 'footer' . $languageId . '.html')) {
            $data = <<<EOF
<!-- MapServer Template -->    
    </body>
</html>
EOF;
            $r = file_put_contents($templateDir . 'footer' . $languageId . '.html', $data);

            if ($r === false) {
                $errorMsg = "Could not open $templateDir for writing";
                GCError::register($errorMsg);
                return;
            }
        }
        $wantedFiles[$templateDir . 'footer' . $languageId . '.html'] = true;

        // I template vengono scritti nella directory del progetto corrente, ma la
        // query non filtrava per progetto: ogni writeMap() riscriveva un file per
        // ogni layer interrogabile di TUTTI i progetti, con una query ciascuno.
        // Stesso filtro gia' applicato dal writer moderno
        // (MapfileDataCache::loadTemplateData).
        $sqlParamsLayers = [];
        $sqlLayers = "SELECT DISTINCT layergroup_name, layer_id, layer_name, layer_title "
            . " FROM " . DB_SCHEMA . ".field "
            . " INNER JOIN " . DB_SCHEMA . ".layer USING(layer_id) "
            . " INNER JOIN " . DB_SCHEMA . ".layergroup USING (layergroup_id) ";
        if (!empty($this->projectName)) {
            $sqlLayers .= " INNER JOIN " . DB_SCHEMA . ".theme USING (theme_id) ";
        }
        $sqlLayers .= " WHERE resultype_id NOT IN (4, 5) AND queryable = 1";
        if (!empty($this->projectName)) {
            $sqlLayers .= " AND project_name = :project_name";
            $sqlParamsLayers[':project_name'] = $this->projectName;
        }
        $sqlLayers .= " ORDER BY layergroup_name, layer_name";
        $stmtLayers = $this->db->prepare($sqlLayers);
        
        $sqlField = "SELECT field_id, field_name, field_header "
            . " FROM " . DB_SCHEMA . ".field "
            . " INNER JOIN " . DB_SCHEMA . ".layer USING(layer_id) "
            . " WHERE resultype_id NOT IN (4, 5) AND layer_id = ? "
            . " ORDER BY field_order, field_id";
        $stmtField = $this->db->prepare($sqlField);
        
        $stmtLayers->execute($sqlParamsLayers);
        $resLayer = $stmtLayers->fetchAll();

        foreach ($resLayer as $item) {
            $templateName = $templateDir . $item['layergroup_name'] . '.' . $item['layer_name'] . $languageId . '.html';

            if ($this->i18n) {
                $item = $this->i18n->translateRow($item, 'layer', $item['layer_id'], ['layer_title', 'layer_id']);
            }

            $data = "<!-- MapServer Template -->
            <table>
            <caption>{$item['layer_title']}</caption>  <!-- Titolo del layer -->
            <tbody>
                <tr>";

            $stmtField->execute([$item['layer_id']]);
            $resField = $stmtField->fetchAll();

            $dataTmp = '';
            foreach ($resField as $field) {
                if ($this->i18n) {
                    $field = $this->i18n->translateRow($field, 'field', $field['field_id'], ['field_header', 'field_name']);
                }

                $data .= "<th>{$field['field_header']}</th>";
                $dataTmp .= '<td>[item name=' . $field['field_name'] . ' format=$value escape=none]</td>';
            }
            $data .= '</tr><tr>' . $dataTmp;
            $data .= '</tr></tbody></table><br/>';

            $wantedFiles[$templateName] = true;
            if (!isset($existingFiles[$templateName]) || file_get_contents($templateName) !== $data) {
                file_put_contents($templateName, $data);
            }
        }

        // Template rimasti da configurazioni precedenti: vanno rimossi, come
        // faceva la cancellazione in blocco.
        foreach (array_keys($existingFiles) as $filename) {
            if (!isset($wantedFiles[$filename])) {
                $r = unlink($filename);
                if ($r === false) {
                    $errorMsg = "Could not delete $filename";
                    GCError::register($errorMsg);
                    return;
                }
            }
        }
    }
}
