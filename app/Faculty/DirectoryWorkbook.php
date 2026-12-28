<?php

namespace App\Faculty;

use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

class DirectoryWorkbook
{
    public function read(string $path): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new RuntimeException('Unable to open the Excel workbook.');
        }
        try {
            $workbook = $this->xml($zip, 'xl/workbook.xml');
            $relations = $this->xml($zip, 'xl/_rels/workbook.xml.rels');
            $shared = [];
            if ($zip->locateName('xl/sharedStrings.xml') !== false) {
                foreach ($this->xml($zip, 'xl/sharedStrings.xml')->xpath('//*[local-name()="si"]') as $item) {
                    $shared[] = implode('', array_map('strval', $item->xpath('.//*[local-name()="t"]')));
                }
            }
            $dates = $this->dateStyles($zip);
            $targets = [];
            foreach ($relations->xpath('//*[local-name()="Relationship"]') as $relation) {
                $targets[(string) $relation['Id']] = (string) $relation['Target'];
            }
            $sheets = [];
            foreach ($workbook->xpath('//*[local-name()="sheets"]/*[local-name()="sheet"]') as $sheet) {
                $attributes = $sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                $target = $targets[(string) $attributes['id']] ?? null;
                if ($target === null || str_contains($target, '..')) {
                    throw new RuntimeException('The workbook contains an invalid worksheet reference.');
                }
                $target = ltrim($target, '/');
                $sheetXml = $this->xml($zip, str_starts_with($target, 'xl/') ? $target : 'xl/'.$target);
                $rows = [];
                foreach ($sheetXml->xpath('//*[local-name()="sheetData"]/*[local-name()="row"]') as $row) {
                    $number = (int) $row['r'];
                    foreach ($row->xpath('./*[local-name()="c"]') as $cell) {
                        $reference = (string) $cell['r'];
                        if (! preg_match('/^([A-Z]+)\d+$/', $reference, $match)) {
                            throw new RuntimeException('The workbook contains an invalid cell reference.');
                        }
                        $values = $cell->xpath('./*[local-name()="v"]');
                        $type = (string) $cell['t'];
                        if ($type === 'inlineStr') {
                            $value = implode('', array_map('strval', $cell->xpath('.//*[local-name()="t"]')));
                        } elseif ($values !== []) {
                            $value = (string) $values[0];
                            if ($type === 's') {
                                if (! array_key_exists((int) $value, $shared)) {
                                    throw new RuntimeException('The workbook contains an invalid shared string.');
                                }
                                $value = $shared[(int) $value];
                            } elseif ($type === 'b') {
                                $value = $value === '1';
                            }
                        } else {
                            continue;
                        }
                        $rows[$number][$match[1]] = [
                            'value' => $value,
                            'excel_date' => $type !== 's' && isset($dates[(int) $cell['s']]),
                        ];
                    }
                }
                $merges = array_map(fn (SimpleXMLElement $merge) => (string) $merge['ref'],
                    $sheetXml->xpath('//*[local-name()="mergeCells"]/*[local-name()="mergeCell"]'));
                $sheets[(string) $sheet['name']] = ['rows' => $rows, 'merges' => $merges];
            }

            return $sheets;
        } finally {
            $zip->close();
        }
    }

    private function xml(ZipArchive $zip, string $name): SimpleXMLElement
    {
        $stat = $zip->statName($name);
        if ($stat === false || $stat['size'] > 30 * 1024 * 1024) {
            throw new RuntimeException("Workbook component {$name} is missing or too large.");
        }
        $content = $zip->getFromName($name);
        if ($content === false) {
            throw new RuntimeException("Unable to read workbook component {$name}.");
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($content, SimpleXMLElement::class, LIBXML_NONET);
            if ($xml === false) {
                throw new RuntimeException("Workbook component {$name} is invalid XML.");
            }

            return $xml;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function dateStyles(ZipArchive $zip): array
    {
        if ($zip->locateName('xl/styles.xml') === false) {
            return [];
        }
        $styles = $this->xml($zip, 'xl/styles.xml');
        $formats = [];
        foreach ($styles->xpath('//*[local-name()="numFmts"]/*[local-name()="numFmt"]') as $format) {
            $formats[(int) $format['numFmtId']] = (string) $format['formatCode'];
        }
        $dates = [];
        foreach ($styles->xpath('//*[local-name()="cellXfs"]/*[local-name()="xf"]') as $index => $style) {
            $id = (int) $style['numFmtId'];
            if (in_array($id, range(14, 22), true) || (isset($formats[$id]) && preg_match('/[ymd]/i', $formats[$id]))) {
                $dates[$index] = true;
            }
        }

        return $dates;
    }
}
