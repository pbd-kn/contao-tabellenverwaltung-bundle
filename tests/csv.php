<?php
declare(strict_types=1);
require getenv('BUNDLE_TEST_AUTOLOAD') ?: dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/src/Backend/CsvTransfer.php';
use Doctrine\DBAL\DriverManager;
use PBDKN\TabellenverwaltungBundle\Backend\CsvTransfer;
function check(bool $condition,string $message): void { if (!$condition) { throw new \RuntimeException($message); } }
function rejects(callable $callback,string $message): void {
    try { $callback(); } catch (\RuntimeException $expected) { return; }
    throw new \LogicException($message);
}
$db=DriverManager::getConnection(['driver'=>'pdo_sqlite','memory'=>true]);
$service=new CsvTransfer($db);
$csv=$service->parse("Firma;Ort;Telefon\r\n\"Müller; GmbH\";\"Konstanz\nBodensee\";+49 123\r\n=SUM(A1);Bonn;0123\r\n");
rejects(fn()=>$service->parse("Firma;Firma\nA;B\n"),'Duplicate headings accepted');
rejects(fn()=>$service->parse("Firma;Ort\nA\n"),'Ragged CSV accepted');
rejects(fn()=>$service->parse(str_repeat('x',CsvTransfer::MAX_BYTES+1)),'Oversize accepted');
$western=$service->parse(mb_convert_encoding("Firma\nMüller\n",'Windows-1252','UTF-8'));
check($western['rows'][0]['Firma']==='Müller','Windows encoding broken');
$tab=$service->parse("Firma\tOrt\nA\tB\n"); check(count($tab['header'])===2,'Tab auto detection failed');
check($csv['rows'][0]['Firma']==='Müller; GmbH' && $csv['rows'][0]['Ort']==="Konstanz\nBodensee" && $csv['rows'][1]['Telefon']==='0123','Quoted, multiline or text values changed');
echo "CSV parser tests passed.\n";
