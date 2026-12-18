import java.io.FileInputStream;
import net.opengis.wfs.FeatureCollectionType;
import org.geotools.data.simple.SimpleFeatureCollection;
import org.geotools.wfs.v1_0.WFSConfiguration_1_0;
import org.geotools.xsd.Parser;

/** Uses the same parser and result checks as GeoServer's WMSLayerIdentifier. */
public class FeatureInfoCheck {
    public static void main(String[] args) throws Exception {
        Parser parser = new Parser(new WFSConfiguration_1_0());
        parser.setStrict(false);
        Object result;
        try (FileInputStream input = new FileInputStream(args[0])) {
            result = parser.parse(input);
        }
        if (!(result instanceof FeatureCollectionType collection)) {
            throw new IllegalStateException("GeoServer would return no collections: " + result.getClass());
        }
        int features = 0;
        int geometries = 0;
        for (Object value : collection.getFeature()) {
            if (!(value instanceof SimpleFeatureCollection items)) {
                throw new IllegalStateException("Not a SimpleFeatureCollection: " + value.getClass());
            }
            try (var iterator = items.features()) {
                while (iterator.hasNext()) {
                    var feature = iterator.next();
                    features++;
                    if (feature.getDefaultGeometry() != null) {
                        geometries++;
                    }
                }
            }
        }
        if (features != Integer.parseInt(args[1]) || geometries != features) {
            throw new IllegalStateException("Features=" + features + ", geometries=" + geometries);
        }
        System.out.println("OK: " + features + " features with geometry");
    }
}
