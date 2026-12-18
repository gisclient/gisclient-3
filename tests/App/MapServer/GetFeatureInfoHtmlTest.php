<?php

use PHPUnit\Framework\TestCase;

/** Exercises the actual PHP endpoint and MapServer, without a spatial database. */
class GetFeatureInfoHtmlTest extends TestCase
{
    private $directory;
    private $mapName;

    protected function setUp(): void
    {
        if (!getenv('GC_TEST_OWS_URL')) {
            $this->markTestSkipped('Set GC_TEST_OWS_URL to an isolated local Author OWS endpoint.');
        }
        require_once __DIR__ . '/../../../config/config.php';
        $this->mapName = 'html_test_' . bin2hex(random_bytes(6));
        $this->directory = ROOT_PATH . 'map/default/' . $this->mapName;
        mkdir($this->directory, 0777, true);
        foreach ([
            'header' => '<html><body>HEADER_OK',
            'footer' => 'FOOTER_OK</body></html>',
            'feature' => '<table><tr><td>FEATURE_HTML_OK</td></tr></table>',
        ] as $name => $body) {
            file_put_contents($this->directory . '/' . $name . '.html', "<!-- MapServer Template -->\n" . $body);
        }
        $map = <<<'MAPFILE'
MAP NAME "html_test" SIZE 101 101 EXTENT -50 -50 50 50
PROJECTION "init=epsg:3857" END
WEB HEADER "TEMPLATE_DIR/header.html" FOOTER "TEMPLATE_DIR/footer.html"
METADATA "wms_title" "HTML test" "ows_enable_request" "*" "wms_srs" "EPSG:3857" "wms_feature_info_mime_type" "text/html,text/plain,application/vnd.ogc.gml" END END
LAYER NAME "point" TYPE POINT STATUS ON TEMPLATE "TEMPLATE_DIR/feature.html"
METADATA "gml_geometries" "shape" "gml_shape_type" "point" END
PROJECTION "init=epsg:3857" END
FEATURE POINTS 0 0 END END
CLASS STYLE COLOR 0 0 0 SIZE 5 END END
END END
MAPFILE;
        file_put_contents($this->directory . '.map', str_replace('TEMPLATE_DIR', $this->mapName, $map));
    }

    protected function tearDown(): void
    {
        if ($this->directory === null) {
            return;
        }
        foreach (glob($this->directory . '/*') as $file) {
            unlink($file);
        }
        rmdir($this->directory);
        unlink($this->directory . '.map');
    }

    public function testRendersRelativeHtmlTemplates(): void
    {
        [$headers, $body] = $this->request();
        $this->assertMatchesRegularExpression('/Content-Type:\s*text\/html/i', $headers);
        $this->assertStringContainsString('HEADER_OK', $body);
        $this->assertStringContainsString('FEATURE_HTML_OK', $body);
        $this->assertStringContainsString('FOOTER_OK', $body);
        $this->assertStringNotContainsString('Content-Type:', $body);
    }

    public function testKeepsThePlainTextResponseType(): void
    {
        [$headers, $body] = $this->request([
            'INFO_FORMAT' => 'text/plain',
        ]);
        $this->assertMatchesRegularExpression('/Content-Type:\s*text\/plain/i', $headers);
        $this->assertStringContainsString('Feature 0', $body);
    }

    public function testReturnsAnEmptyHtmlPageWhenNoFeatureMatches(): void
    {
        [$headers, $body] = $this->request([
            'X' => 0,
            'Y' => 0,
        ]);
        $this->assertMatchesRegularExpression('/Content-Type:\s*text\/html/i', $headers);
        $this->assertStringContainsString('HEADER_OKFOOTER_OK', $body);
        $this->assertStringNotContainsString('FEATURE_HTML_OK', $body);
    }

    public function testReturnsValidHtmlWithoutMatchesWithLayerHeadersOnly(): void
    {
        $mapFile = $this->directory . '.map';
        $map = file_get_contents($mapFile);
        $headers = 'HEADER "' . $this->mapName . '/header.html" FOOTER "' . $this->mapName . '/footer.html"';
        $map = str_replace('WEB ' . $headers, 'WEB', $map);
        $map = str_replace('LAYER NAME "point"', 'LAYER ' . $headers . ' NAME "point"', $map);
        file_put_contents($mapFile, $map);

        [$responseHeaders, $body] = $this->request([
            'X' => 0,
            'Y' => 0,
        ]);
        $this->assertMatchesRegularExpression('/Content-Type:\\s*text\\/html/i', $responseHeaders);
        $this->assertStringContainsString('<!doctype html>', $body);
        $this->assertStringContainsString('No matching features found.', $body);
        $this->assertStringNotContainsString('Content-Type:', $body);
    }

    public function testGmlReturnsAFeatureCollectionWithGeometry(): void
    {
        [$headers, $body] = $this->request([
            'INFO_FORMAT' => 'application/vnd.ogc.gml',
        ]);
        $this->assertMatchesRegularExpression('/Content-Type:\\s*application\\/vnd.ogc.gml/i', $headers);
        $xml = new DOMDocument();
        $this->assertTrue($xml->loadXML($body));
        $xpath = new DOMXPath($xml);
        $xpath->registerNamespace('wfs', 'http://www.opengis.net/wfs');
        $xpath->registerNamespace('gml', 'http://www.opengis.net/gml');
        $this->assertSame(1, $xpath->query('/wfs:FeatureCollection/gml:featureMember')->length);
        $this->assertSame(1, $xpath->query('//gml:Point')->length);
        $this->assertStringNotContainsString('msGMLOutput', $body);
    }

    public function testGmlReturnsAnEmptyFeatureCollectionWithoutMatches(): void
    {
        [, $body] = $this->request([
            'INFO_FORMAT' => 'application/vnd.ogc.gml',
            'X' => 0,
            'Y' => 0,
        ]);
        $xml = new DOMDocument();
        $this->assertTrue($xml->loadXML($body));
        $this->assertSame('FeatureCollection', $xml->documentElement->localName);
        $this->assertSame(0, $xml->getElementsByTagNameNS('http://www.opengis.net/gml', 'featureMember')->length);
    }

    public function testBasicAuthenticationThroughApacheAcceptsValidAndRejectsInvalidCredentials(): void
    {
        $username = 'ows_basic_' . bin2hex(random_bytes(6));
        $password = bin2hex(random_bytes(12));
        $db = GCApp::getDB();
        $insert = $db->prepare('INSERT INTO ' . DB_SCHEMA . '.users (username, enc_pwd) VALUES (?, ?)');
        $insert->execute([$username, md5($password)]);
        try {
            [$headers, $body] = $this->request([], ['Authorization: Basic ' . base64_encode($username . ':' . $password)]);
            $this->assertStringContainsString('200 OK', $headers);
            $this->assertStringContainsString('FEATURE_HTML_OK', $body);

            [$headers, $body] = $this->request([], ['Authorization: Basic ' . base64_encode($username . ':incorrect')]);
            $this->assertStringContainsString('401 Unauthorized', $headers);
            $this->assertStringContainsString('WWW-Authenticate: Basic', $headers);
            $this->assertStringNotContainsString('FEATURE_HTML_OK', $body);
        } finally {
            $delete = $db->prepare('DELETE FROM ' . DB_SCHEMA . '.users WHERE username = ?');
            $delete->execute([$username]);
        }
    }

    public function testDoesNotLeakNestedHeadersWhenATemplateIsMissing(): void
    {
        unlink($this->directory . '/header.html');
        [$headers, $body] = $this->request();
        $this->assertMatchesRegularExpression('/Content-Type:\s*application\/vnd\.ogc\.se_xml/i', $headers);
        $this->assertStringContainsString('<ServiceExceptionReport', $body);
        $this->assertStringContainsString('Unable to access file', $body);
        $this->assertStringNotContainsString('Content-Type:', $body);
    }

    private function request(array $overrides = [], array $headers = []): array
    {
        $parameters = array_replace([
            'PROJECT' => 'default',
            'MAP' => $this->mapName,
            'SERVICE' => 'WMS',
            'VERSION' => '1.1.1',
            'REQUEST' => 'GetFeatureInfo',
            'LAYERS' => 'point',
            'QUERY_LAYERS' => 'point',
            'STYLES' => '',
            'SRS' => 'EPSG:3857',
            'BBOX' => '-50,-50,50,50',
            'WIDTH' => 101,
            'HEIGHT' => 101,
            'X' => 50,
            'Y' => 50,
            'FORMAT' => 'image/png',
            'INFO_FORMAT' => 'text/html',
        ], $overrides);
        $context = stream_context_create([
            'http' => [
                'timeout' => 15,
                'header' => implode("\r\n", $headers),
                'ignore_errors' => true,
            ],
        ]);
        $body = file_get_contents(getenv('GC_TEST_OWS_URL') . '?' . http_build_query($parameters), false, $context);
        $this->assertNotFalse($body);
        return [implode("\n", $http_response_header), $body];
    }
}
