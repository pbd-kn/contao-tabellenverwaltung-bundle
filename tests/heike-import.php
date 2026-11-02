<?php
declare(strict_types=1);
require getenv('BUNDLE_TEST_AUTOLOAD') ?: dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/src/Backend/HeikePriceImport.php';
use Doctrine\DBAL\DriverManager;
use PBDKN\TabellenverwaltungBundle\Backend\HeikePriceImport;
function check(bool $ok, string $message): void { if (!$ok) { throw new RuntimeException($message); } }
function rejected(callable $action, string $part): void {
    try { $action(); } catch (RuntimeException $e) { check(str_contains($e->getMessage(), $part), 'Unexpected error: '.$e->getMessage()); return; }
    throw new RuntimeException('Expected rejection: '.$part);
}
function database(): \Doctrine\DBAL\Connection {
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE tl_directory (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT, tstamp INTEGER, columns BLOB)');
    $db->executeStatement('CREATE TABLE tl_directory_entry (id INTEGER PRIMARY KEY AUTOINCREMENT, pid INTEGER, tstamp INTEGER, sorting INTEGER, legacyId INTEGER, title TEXT, published TEXT, data BLOB, UNIQUE(pid,legacyId))');
    $db->executeStatement('CREATE TABLE tl_heike_preisliste (id INTEGER PRIMARY KEY, Artikel TEXT, Kategorie TEXT, Subkategorie TEXT, Beschreibung TEXT, PreisStueck2_5 TEXT, PreisPaar2_5 TEXT, PreisStueck2_3 TEXT, PreisPaar2_3 TEXT, PreisStueckEK TEXT, PreisPaarEK TEXT, import_source BLOB, listTpl TEXT, sorting INTEGER, tstamp INTEGER, pid INTEGER, Zusatzfeld TEXT)');
    foreach ([7, 29] as $id) {
        $db->insert('tl_heike_preisliste', ['id'=>$id, 'Artikel'=>'Änhänger '.$id, 'Kategorie'=>'001', 'Subkategorie'=>'Ösen', 'Beschreibung'=>"Zeile 1\nZeile 2; \"Text\"", 'PreisStueck2_5'=>'12.30', 'PreisPaar2_5'=>'0.00', 'PreisStueck2_3'=>'', 'PreisPaar2_3'=>null, 'PreisStueckEK'=>'4,50', 'PreisPaarEK'=>'8.00', 'import_source'=>"\x00\xffUUID", 'listTpl'=>'list_custom', 'sorting'=>256, 'tstamp'=>123, 'pid'=>5, 'Zusatzfeld'=>'Erhalten']);
    }
    return $db;
}
$db = database();
$source = $db->fetchAllAssociative('SELECT * FROM tl_heike_preisliste ORDER BY id');
$import = new HeikePriceImport($db);
$preview = $import->preview('Heike Preisliste');
check($preview['count'] === 2, 'Wrong preview count');
check((int)$db->fetchOne('SELECT COUNT(*) FROM tl_directory') === 0, 'Preview wrote data');
$id = $import->execute('Heike Preisliste', $preview['fingerprint']);
$entries = $db->fetchAllAssociative('SELECT * FROM tl_directory_entry WHERE pid=? ORDER BY legacyId', [$id]);
check(count($entries) === 2, 'Missing entries');
foreach ($entries as $index => $entry) {
    $data = array_column(unserialize($entry['data'], ['allowed_classes'=>false]), 'value', 'key');
    check($data['HeikeQuellId'] === (string)$source[$index]['id'], 'Origin lost');
    check((int)$entry['legacyId'] === $source[$index]['id'], 'Legacy ID lost');
    check($entry['published'] === '', 'Entry published');
    check($entry['title'] === $source[$index]['Artikel'], 'Article title changed');
    foreach ($source[$index] as $key => $value) {
        $actual = $key === 'import_source' ? base64_decode($data['import_source_base64'], true) : $data[$key];
        check($actual === $value, 'Changed field: '.$key);
    }
}
check($source === $db->fetchAllAssociative('SELECT * FROM tl_heike_preisliste ORDER BY id'), 'Source modified');
rejected(fn() => $import->execute('Heike Preisliste', $preview['fingerprint']), 'existiert');
$db->update('tl_directory', ['title'=>'Umbenannt'], ['id'=>$id]);
rejected(fn() => $import->preview('Anderer Name'), 'bereits');
$db = database(); $import = new HeikePriceImport($db);
$preview = $import->preview('Preise');
$db->update('tl_heike_preisliste', ['PreisStueck2_5'=>'99.00'], ['id'=>7]);
rejected(fn() => $import->execute('Preise', $preview['fingerprint']), 'geändert');
check((int)$db->fetchOne('SELECT COUNT(*) FROM tl_directory') === 0, 'Stale preview left a target');
$preview = $import->preview('Preise');
$db->executeStatement("CREATE TRIGGER reject_second BEFORE INSERT ON tl_directory_entry WHEN NEW.legacyId=29 BEGIN SELECT RAISE(ABORT, 'Simulierter Fehler'); END");
try { $import->execute('Preise', $preview['fingerprint']); throw new LogicException('Expected database error'); } catch (\Doctrine\DBAL\Exception $e) {}
check((int)$db->fetchOne('SELECT COUNT(*) FROM tl_directory') === 0, 'Failed import left directory');
check((int)$db->fetchOne('SELECT COUNT(*) FROM tl_directory_entry') === 0, 'Failed import left partial entries');
$db->executeStatement('DROP TRIGGER reject_second');
$db->executeStatement("CREATE TRIGGER alter_source AFTER INSERT ON tl_directory_entry BEGIN UPDATE tl_heike_preisliste SET Artikel='Changed' WHERE id=7; END");
rejected(fn() => $import->execute('Preise', $preview['fingerprint']), 'während');
check((int)$db->fetchOne('SELECT COUNT(*) FROM tl_directory') === 0, 'Concurrent change left target');
check($db->fetchOne('SELECT Artikel FROM tl_heike_preisliste WHERE id=7') === 'Änhänger 7', 'Transaction did not roll back');
$db = database(); $db->executeStatement('DELETE FROM tl_heike_preisliste');
rejected(fn() => (new HeikePriceImport($db))->preview('Leer'), 'keine Datensätze');
$db->executeStatement('DROP TABLE tl_heike_preisliste');
rejected(fn() => (new HeikePriceImport($db))->preview('Fehlt'), 'Tabelle fehlt');
echo "Heike import checks passed: preview, every source field, binary UUID, null/empty/zero prices, source IDs, unchanged source, duplicate protection after rename, stale preview, rollback and source changes.\n";
