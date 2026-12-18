<?php

namespace GisClient\Author\Utils;

use DOMDocument;
use DOMElement;

/** Adapt MapServer's private GetFeatureInfo envelope to a GML2/WFS collection. */
class FeatureInfoGml
{
    private const WFS = 'http://www.opengis.net/wfs';
    private const GML = 'http://www.opengis.net/gml';
    private const FEATURE = 'http://www.mapserver.org/';

    public static function toFeatureCollection(string $body): string
    {
        $source = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $source->loadXML($body, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (!$loaded || !$source->documentElement || $source->documentElement->tagName !== 'msGMLOutput') {
            // In particular, preserve ServiceExceptionReport responses verbatim.
            return $body;
        }
        $output = new DOMDocument('1.0', 'UTF-8');
        $root = $output->createElementNS(self::WFS, 'wfs:FeatureCollection');
        $output->appendChild($root);
        foreach ($source->documentElement->childNodes as $layer) {
            if (!$layer instanceof DOMElement) {
                continue;
            }
            foreach ($layer->childNodes as $feature) {
                if (!$feature instanceof DOMElement || substr($feature->localName, -8) !== '_feature') {
                    continue;
                }
                $member = $output->createElementNS(self::GML, 'gml:featureMember');
                $root->appendChild($member);
                $item = $output->createElementNS(self::FEATURE, 'feature:' . substr($feature->localName, 0, -8));
                $member->appendChild($item);
                foreach ($feature->attributes as $attribute) {
                    $item->setAttributeNS($attribute->namespaceURI, $attribute->nodeName, $attribute->nodeValue);
                }
                foreach ($feature->childNodes as $property) {
                    if (!$property instanceof DOMElement) {
                        continue;
                    }
                    if ($property->namespaceURI) {
                        $item->appendChild($output->importNode($property, true));
                    } else {
                        $field = $output->createElementNS(self::FEATURE, 'feature:' . $property->localName);
                        $item->appendChild($field);
                        foreach ($property->attributes as $attribute) {
                            $field->setAttributeNS($attribute->namespaceURI, $attribute->nodeName, $attribute->nodeValue);
                        }
                        foreach ($property->childNodes as $value) {
                            $field->appendChild($output->importNode($value, true));
                        }
                    }
                }
            }
        }
        return $output->saveXML();
    }
}
