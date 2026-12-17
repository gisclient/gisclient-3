<?php

use GisClient\MapServer\Writer\MapfileDataCache;
use GisClient\MapServer\Writer\MapfileGenerator;
use PHPUnit\Framework\TestCase;

class WmsHtmlFieldVisibilityTest extends TestCase
{
    /**
     * @dataProvider writers
     */
    public function testTemplatesRespectFieldVisibility(string $implementation): void
    {
        if (!getenv('GC_TEST_TEMPLATE_DB')) {
            $this->markTestSkipped('Set GC_TEST_TEMPLATE_DB for an isolated database with the default sample project.');
        }
        require_once __DIR__ . '/../../../config/config.php';
        require_once ADMIN_PATH . 'lib/gcMapfile.class.php';
        $db = GCApp::getDB();
        $directory = sys_get_temp_dir() . '/wms_fields_' . bin2hex(random_bytes(6)) . '/';
        mkdir($directory);
        $db->beginTransaction();
        try {
            $layer = $db->query("SELECT l.layer_id, lg.layergroup_name, l.layer_name
                FROM " . DB_SCHEMA . ".layer l
                JOIN " . DB_SCHEMA . ".layergroup lg USING (layergroup_id)
                JOIN " . DB_SCHEMA . ".theme t USING (theme_id)
                WHERE t.project_name = 'default' AND
                    (SELECT count(*) FROM " . DB_SCHEMA . ".field f WHERE f.layer_id = l.layer_id) >= 6
                ORDER BY l.layer_id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            $this->assertNotFalse($layer, 'The sample project must contain a layer with six fields.');
            $layerId = (int) $layer['layer_id'];
            $db->exec('UPDATE ' . DB_SCHEMA . '.layer SET queryable = 1 WHERE layer_id = ' . $layerId);
            $db->exec('UPDATE ' . DB_SCHEMA . '.field SET resultype_id = 5 WHERE layer_id = ' . $layerId);
            $fields = $db->query('SELECT field_id FROM ' . DB_SCHEMA . '.field WHERE layer_id = ' . $layerId . ' ORDER BY field_id LIMIT 6')->fetchAll(PDO::FETCH_COLUMN);
            $update = $db->prepare('UPDATE ' . DB_SCHEMA . '.field SET resultype_id = ?, field_header = ? WHERE field_id = ?');
            foreach ([1, 4, 5, 10, 20, 30] as $index => $mode) {
                $update->execute([$mode, 'VISIBILITY_' . $mode, $fields[$index]]);
            }
            $generate = static function () use ($implementation, $db, $directory): void {
                if ($implementation === 'optimized') {
                    $cache = new MapfileDataCache($db);
                    $cache->loadTemplateData('default');
                    $writer = new MapfileGenerator($cache);
                } else {
                    $writer = new gcMapfile();
                }
                $writer->projectName = 'default';
                $writer->_writeTemplateWms($directory);
            };
            $generate();
            $template = $directory . 'template_wms/' . $layer['layergroup_name'] . '.' . $layer['layer_name'] . '.html';
            $html = file_get_contents($template);
            foreach ([1, 10, 20, 30] as $mode) {
                $this->assertStringContainsString('<th>VISIBILITY_' . $mode . '</th>', $html);
            }
            foreach ([4, 5] as $mode) {
                $this->assertStringNotContainsString('<th>VISIBILITY_' . $mode . '</th>', $html);
            }
            // Regeneration must remove a previously published template when no fields remain exposed.
            $db->exec('UPDATE ' . DB_SCHEMA . '.field SET resultype_id = 5 WHERE layer_id = ' . $layerId);
            $generate();
            $this->assertFileDoesNotExist($template);
        } finally {
            $db->rollBack();
            foreach (glob($directory . 'template_wms/*') as $file) {
                unlink($file);
            }
            if (is_dir($directory . 'template_wms')) {
                rmdir($directory . 'template_wms');
            }
            rmdir($directory);
        }
    }

    public function writers(): array
    {
        return [['optimized'], ['legacy']];
    }
}
