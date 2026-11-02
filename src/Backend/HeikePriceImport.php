<?php
declare(strict_types=1);
namespace PBDKN\TabellenverwaltungBundle\Backend;
use Doctrine\DBAL\Connection;

/** Copies the legacy price list without touching its schema or contents. */
final class HeikePriceImport
{
    private Connection $db;
    private const MARKER = 'HeikeQuellId';
    public function __construct(Connection $db) { $this->db = $db; }

    public function preview(string $title): array
    {
        $title = trim($title);
        if ($title === '' || strlen($title) > 255) { throw new \InvalidArgumentException('Bitte einen Zielnamen mit 1–255 Bytes eingeben.'); }
        $tables = $this->db->createSchemaManager()->listTableNames();
        foreach (['tl_heike_preisliste', 'tl_directory', 'tl_directory_entry'] as $table) {
            if (!in_array($table, $tables, true)) { throw new \RuntimeException('Tabelle fehlt: '.$table.'. Bitte zuerst die Datenbankinstallation prüfen.'); }
        }
        $this->assertNewTarget($title);
        $rows = $this->db->fetchAllAssociative('SELECT * FROM tl_heike_preisliste ORDER BY id');
        if (!$rows) { throw new \RuntimeException('Die bisherige Preisliste enthält keine Datensätze.'); }
        $required = ['id', 'Artikel', 'Kategorie', 'Subkategorie', 'Beschreibung', 'PreisStueck2_5', 'PreisPaar2_5', 'PreisStueck2_3', 'PreisPaar2_3', 'PreisStueckEK', 'PreisPaarEK'];
        foreach ($required as $key) {
            if (!array_key_exists($key, $rows[0])) { throw new \RuntimeException('Erwartete Quellspalte fehlt: '.$key); }
        }
        $columns = [['key' => self::MARKER, 'value' => 'Ursprüngliche Heike-ID']];
        foreach (array_keys($rows[0]) as $key) {
            $targetKey = $key === 'import_source' ? 'import_source_base64' : $key;
            if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/D', $targetKey) || $targetKey === self::MARKER) { throw new \RuntimeException('Nicht unterstützte Quellspalte: '.$key); }
            $columns[] = ['key' => $targetKey, 'value' => $targetKey];
        }
        $keys = array_column($columns, 'key');
        if (count($keys) !== count(array_unique($keys))) { throw new \RuntimeException('Quellspalten ergeben doppelte Zielschlüssel.'); }
        foreach ($rows as &$row) {
            foreach ($row as &$value) {
                if (is_resource($value)) { $value = stream_get_contents($value); }
            }
            unset($value);
        }
        unset($row);
        return ['title' => $title, 'count' => count($rows), 'fingerprint' => hash('sha256', serialize($rows)), 'columns' => $columns, 'rows' => $rows];
    }

    public function execute(string $title, string $fingerprint): int
    {
        return $this->db->transactional(function (Connection $db) use ($title, $fingerprint): int {
            $preview = $this->preview($title);
            if (!hash_equals($preview['fingerprint'], $fingerprint)) { throw new \RuntimeException('Die Quelldaten wurden seit der Vorschau geändert. Bitte eine neue Vorschau erstellen.'); }
            $db->insert('tl_directory', ['title' => $preview['title'], 'tstamp' => time(), 'columns' => serialize($preview['columns'])]);
            $pid = (int) $db->lastInsertId();
            foreach ($preview['rows'] as $index => $row) {
                $data = [['key' => self::MARKER, 'value' => (string) $row['id']]];
                foreach ($row as $key => $value) {
                    // A file UUID is binary; encode it reversibly for a text-based directory.
                    $data[] = ['key' => $key === 'import_source' ? 'import_source_base64' : $key, 'value' => $key === 'import_source' && $value !== null ? base64_encode((string) $value) : $value];
                }
                $db->insert('tl_directory_entry', [
                    'pid' => $pid, 'tstamp' => time(), 'sorting' => ($index + 1) * 128,
                    'legacyId' => $row['id'], 'title' => mb_substr(trim((string) $row['Artikel']) ?: 'Artikel '.$row['id'], 0, 255),
                    'published' => '', 'data' => serialize($data),
                ]);
                $stored = $db->fetchOne('SELECT data FROM tl_directory_entry WHERE id=?', [$db->lastInsertId()]);
                if (is_resource($stored)) { $stored = stream_get_contents($stored); }
                if ($stored !== serialize($data)) { throw new \RuntimeException('Die Kontrolle der kopierten Feldwerte ist fehlgeschlagen. Übernahme zurückgerollt.'); }
            }
            $current = $db->fetchAllAssociative('SELECT * FROM tl_heike_preisliste ORDER BY id');
            foreach ($current as &$row) { foreach ($row as &$value) { if (is_resource($value)) { $value = stream_get_contents($value); } } unset($value); } unset($row);
            if (!hash_equals($fingerprint, hash('sha256', serialize($current)))) { throw new \RuntimeException('Die Quelldaten wurden während der Übernahme geändert. Übernahme zurückgerollt.'); }
            if ((int) $db->fetchOne('SELECT COUNT(*) FROM tl_directory_entry WHERE pid=?', [$pid]) !== $preview['count']) { throw new \RuntimeException('Die Anzahl der kopierten Einträge stimmt nicht überein.'); }
            return $pid;
        });
    }

    private function assertNewTarget(string $title): void
    {
        foreach ($this->db->fetchAllAssociative('SELECT title,columns FROM tl_directory') as $directory) {
            if ($directory['title'] === $title) { throw new \RuntimeException('Eine Tabelle mit diesem Namen existiert bereits.'); }
            $columns = $directory['columns'];
            if (is_resource($columns)) { $columns = stream_get_contents($columns); }
            $columns = @unserialize((string) $columns, ['allowed_classes' => false]);
            if (is_array($columns) && in_array(self::MARKER, array_column($columns, 'key'), true)) { throw new \RuntimeException('Die Besslich-Preisliste wurde bereits übernommen. Keine erneute Kopie angelegt.'); }
        }
    }
}
