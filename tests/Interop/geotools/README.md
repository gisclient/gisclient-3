# GetFeatureInfo interoperability check

This optional check uses the GeoTools WFS 1.0 parser used by GeoServer's
`WMSLayerIdentifier`, including the EPSG database. Java 17+ and Maven are needed
only for this check, not for Author or the PHP test suite.

Save a GetFeatureInfo response requested with `INFO_FORMAT=application/vnd.ogc.gml`
as `/tmp/feature-info.gml`. Use an object with known attributes and geometry.
From this directory:

```sh
mvn dependency:build-classpath -Dmdep.outputFile=/tmp/feature-info-classpath
javac -d /tmp -cp "$(cat /tmp/feature-info-classpath)" FeatureInfoCheck.java
java -cp "/tmp:$(cat /tmp/feature-info-classpath)" FeatureInfoCheck /tmp/feature-info.gml 1
```

The final argument is the expected feature count; use `0` for an empty response.
The check also requires a parsed geometry for every returned feature. The native
MapServer `msGMLOutput` response fails the collection check; the adapted
`wfs:FeatureCollection` must preserve the feature count and geometries.
