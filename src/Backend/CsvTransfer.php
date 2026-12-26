<?php
declare(strict_types=1);
namespace PBDKN\TabellenverwaltungBundle\Backend;

use Doctrine\DBAL\Connection;

final class CsvTransfer
{
    public const MAX_BYTES = 5242880;
    public const MAX_ROWS = 10000;
    public function __construct(private Connection $db) {}

    public function parse(string $contents, string $delimiter = 'auto'): array
    {
        if (strlen($contents) > self::MAX_BYTES) { throw new \RuntimeException('Die CSV darf höchstens 5 MB groß sein.'); }
        $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents);
        if (!mb_check_encoding($contents, 'UTF-8')) { $contents = mb_convert_encoding($contents, 'UTF-8', 'Windows-1252'); }
        if (str_contains($contents, "\0")) { throw new \RuntimeException('Bitte eine CSV als UTF-8 oder Windows-1252 speichern, nicht als UTF-16.'); }
        $stream = fopen('php://temp', 'w+b');
        try {
            fwrite($stream, $contents);
            if ($delimiter === 'auto') {
                $best = 0;
                foreach ([';', ',', "\t"] as $candidate) {
                    rewind($stream);
                    $header = fgetcsv($stream, 0, $candidate, '"', '');
                    if (is_array($header) && count($header) > $best) { $best=count($header); $delimiter=$candidate; }
                }
            }
            if (!in_array($delimiter, [';', ',', "\t"], true)) { throw new \RuntimeException('Ungültiges Trennzeichen.'); }
            rewind($stream);
            $header = fgetcsv($stream, 0, $delimiter, '"', '');
            if (!$header) { throw new \RuntimeException('Die CSV ist leer.'); }
            $header = array_map(static fn($v)=>trim((string)$v), $header);
            if (in_array('', $header, true) || count(array_unique($header)) !== count($header)) { throw new \RuntimeException('Spaltenüberschriften müssen eindeutig und ausgefüllt sein.'); }
            $rows = [];
            while (($row=fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
                if ($row === [null]) { continue; }
                if (count($row) !== count($header)) { throw new \RuntimeException('CSV-Datensatz '.(count($rows)+1).' hat eine falsche Spaltenanzahl.'); }
                $rows[] = array_combine($header, $row);
                if (count($rows)>self::MAX_ROWS) { throw new \RuntimeException('Höchstens 10.000 Datensätze pro Import.'); }
            }
            if (!$rows) { throw new \RuntimeException('Die CSV enthält keine Datensätze.'); }
            return ['header'=>$header, 'rows'=>$rows];
        } finally { fclose($stream); }
    }
}
