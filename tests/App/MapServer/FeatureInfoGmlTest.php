<?php

use GisClient\Author\Utils\FeatureInfoGml;
use PHPUnit\Framework\TestCase;

class FeatureInfoGmlTest extends TestCase
{
    public function testConvertsMultipleLayersAndPreservesAttributesAndGeometry(): void
    {
        $body = '<msGMLOutput xmlns:gml="http://www.opengis.net/gml" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . '<ogc_s3_v2_1.s3_layer><gml:name>S3</gml:name><ogc_s3_v2_1.s3_feature fid="s3.91229">'
            . '<obj_id>91229</obj_id><note>A &amp; B</note><empty/><nil xsi:nil="true"/>'
            . '<the_geom><gml:Polygon srsName="EPSG:6708"><gml:outerBoundaryIs><gml:LinearRing><gml:coordinates>0,0 1,0 1,1 0,0</gml:coordinates></gml:LinearRing></gml:outerBoundaryIs></gml:Polygon></the_geom>'
            . '</ogc_s3_v2_1.s3_feature></ogc_s3_v2_1.s3_layer>'
            . '<point_layer><point_feature><label>Tree</label></point_feature></point_layer></msGMLOutput>';
        $result = FeatureInfoGml::toFeatureCollection($body);
        $xml = new DOMDocument();
        $this->assertTrue($xml->loadXML($result));
        $xpath = new DOMXPath($xml);
        $xpath->registerNamespace('gml', 'http://www.opengis.net/gml');
        $xpath->registerNamespace('feature', 'http://www.mapserver.org/');
        $this->assertSame(2, $xpath->query('//gml:featureMember')->length);
        $this->assertSame('A & B', $xpath->evaluate('string(//feature:note)'));
        $this->assertSame('s3.91229', $xpath->evaluate('string(//feature:ogc_s3_v2_1.s3/@fid)'));
        $this->assertSame('EPSG:6708', $xpath->evaluate('string(//gml:Polygon/@srsName)'));
        $this->assertSame('0,0 1,0 1,1 0,0', $xpath->evaluate('string(//gml:coordinates)'));
        $this->assertSame(1, $xpath->query('//feature:empty')->length);
        $this->assertStringContainsString('xsi:nil="true"', $result);
    }

    public function testDoesNotChangeErrorsOrOtherResponses(): void
    {
        foreach (['<ServiceExceptionReport><ServiceException>SQL failed</ServiceException></ServiceExceptionReport>', '<wfs:FeatureCollection xmlns:wfs="http://www.opengis.net/wfs"/>', 'invalid XML'] as $body) {
            $this->assertSame($body, FeatureInfoGml::toFeatureCollection($body));
        }
    }
}
