<?php
declare(strict_types=1);
namespace PBDKN\TabellenverwaltungBundle\InsertTags;

use Doctrine\DBAL\Connection;

final class TableInsertTags
{
    public function __construct(private Connection $db) {}

    /** Return false only for tags belonging to another extension. */
    public function replace(string $tag)
    {
        $parts=explode('::',$tag);
        $type=array_shift($parts);
        if (!in_array($type,['direntry','tabelle'],true)) { return false; }
        $parts=array_map(static fn(string $value): string => html_entity_decode($value,ENT_QUOTES|ENT_HTML5,'UTF-8'),$parts);
        if (in_array('', $parts, true)) { return ''; }
        if ($type==='direntry') {
            if (count($parts)!==2) { return ''; }
            $entry=$this->findByName($parts[0],$parts[1]);
            return $entry ? (string)$entry['id'] : '';
        }
        if (count($parts)===2 && ctype_digit($parts[0])) {
            $entry=$this->db->fetchAssociative("SELECT id,title,data FROM tl_directory_entry WHERE id=? AND published='1'",[(int)$parts[0]]);
            $field=$parts[1];
        } elseif (count($parts)===3) {
            $entry=$this->findByName($parts[0],$parts[1]);
            $field=$parts[2];
        } else { return ''; }
        if (!$entry) { return ''; }
        if ($field==='_title') { return $this->escape($entry['title']); }
        if ($field==='_id') { return (string)$entry['id']; }
        $data=$entry['data'];
        if (is_resource($data)) { $data=stream_get_contents($data); }
        $fields=is_string($data)?@unserialize($data,['allowed_classes'=>false]):[];
        if (!is_array($fields)) { return ''; }
        $values=[];
        foreach ($fields as $item) {
            if (is_array($item) && isset($item['key'])) { $values[(string)$item['key']]=(string)($item['value']??''); }
        }
        if ($field==='*') {
            $values['_id']=(int)$entry['id'];
            $values['_title']=(string)$entry['title'];
            return json_encode((object)$values, JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);
        }
        return array_key_exists($field,$values) ? $this->escape($values[$field]) : '';
    }

    private function findByName(string $directory,string $title): ?array
    {
        $condition=ctype_digit($directory)?'d.id=?':'d.title=?';
        $rows=$this->db->fetchAllAssociative(
            "SELECT e.id,e.title,e.data FROM tl_directory_entry e INNER JOIN tl_directory d ON d.id=e.pid WHERE ".$condition." AND e.title=? AND e.published='1'",
            [$directory,$title]
        );
        return count($rows)===1 ? $rows[0] : null;
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    }
}
