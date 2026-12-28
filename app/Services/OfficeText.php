<?php

namespace App\Services;

use ZipArchive;

/**
 * Plain text from Word, Excel and PowerPoint files, read straight from their XML so no Office library is needed.
 */
class OfficeText
{
    public const WORD = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    public const EXCEL = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    public const POWERPOINT = 'application/vnd.openxmlformats-officedocument.presentationml.presentation';

    public static function supports(string $mimeType): bool
    {
        return in_array($mimeType, [self::WORD, self::EXCEL, self::POWERPOINT], true);
    }

    /**
     * @throws \RuntimeException When the file is not a readable Office document.
     */
    public function extract(string $contents, string $mimeType): string
    {
        $path = tempnam(sys_get_temp_dir(), 'office');
        file_put_contents($path, $contents);
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            unlink($path);

            throw new \RuntimeException('The file is not a readable Office document.');
        }
        try {
            return trim(match ($mimeType) {
                self::WORD => $this->word($zip),
                self::EXCEL => $this->excel($zip),
                self::POWERPOINT => $this->powerPoint($zip),
            });
        } finally {
            $zip->close();
            unlink($path);
        }
    }

    private function word(ZipArchive $zip): string
    {
        $parts = ['word/document.xml'];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = $zip->getNameIndex($index);
            if (preg_match('#^word/(header|footer|footnotes)\d*\.xml$#', $name)) {
                $parts[] = $name;
            }
        }

        return collect($parts)->map(fn (string $part) => $this->paragraphs((string) $zip->getFromName($part), 'w'))->filter()->implode("\n\n");
    }

    private function powerPoint(ZipArchive $zip): string
    {
        $slides = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            if (preg_match('#^ppt/slides/slide(\d+)\.xml$#', $zip->getNameIndex($index), $match)) {
                $slides[(int) $match[1]] = $this->paragraphs((string) $zip->getFromIndex($index), 'a');
            }
        }
        ksort($slides);

        return collect($slides)->map(fn (string $text, int $number) => "Slide {$number}\n{$text}")->implode("\n\n");
    }

    /**
     * Every sheet as tab-separated rows, under its name.
     */
    private function excel(ZipArchive $zip): string
    {
        $strings = [];
        if ($shared = $zip->getFromName('xl/sharedStrings.xml')) {
            foreach ($this->xml($shared)->si as $item) {
                $strings[] = $this->xmlText($item);
            }
        }
        $targets = [];
        foreach ($this->xml((string) $zip->getFromName('xl/_rels/workbook.xml.rels'))->Relationship as $relationship) {
            $targets[(string) $relationship['Id']] = 'xl/'.ltrim(preg_replace('#^/?xl/#', '', (string) $relationship['Target']), '/');
        }
        $workbook = $this->xml((string) $zip->getFromName('xl/workbook.xml'));
        $sheets = [];
        foreach ($workbook->sheets->sheet as $sheet) {
            $relationshipId = (string) $sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
            $xml = $zip->getFromName($targets[$relationshipId] ?? '');
            if ($xml === false) {
                continue;
            }
            $rows = [];
            foreach ($this->xml($xml)->sheetData->row as $row) {
                $cells = [];
                $position = -1;
                foreach ($row->c as $cell) {
                    $position = isset($cell['r']) ? $this->column((string) $cell['r']) : $position + 1;
                    $cells[$position] = match ((string) $cell['t']) {
                        's' => $strings[(int) $cell->v] ?? '',
                        'inlineStr' => $this->xmlText($cell->is),
                        default => (string) $cell->v,
                    };
                }
                if (array_filter($cells, fn (string $value) => trim($value) !== '')) {
                    $filled = array_replace(array_fill(0, max(array_keys($cells)) + 1, ''), $cells);
                    $rows[] = implode("\t", array_map(fn (string $value) => str_replace(["\t", "\n", "\r"], ' ', $value), $filled));
                }
            }
            $sheets[] = 'Sheet: '.$sheet['name']."\n".implode("\n", $rows);
        }

        return implode("\n\n", $sheets);
    }

    /**
     * Text of a Word or PowerPoint part, one line per paragraph.
     */
    private function paragraphs(string $xml, string $prefix): string
    {
        $xml = preg_replace(["#</{$prefix}:p>#", "#<{$prefix}:(tab|br)\\b[^>]*/>#"], ["\n", ' '], $xml);

        return trim(preg_replace("/\n{3,}/", "\n\n", html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8')));
    }

    private function xml(string $contents): \SimpleXMLElement
    {
        $xml = simplexml_load_string($contents, options: LIBXML_NONET);
        if ($xml === false) {
            throw new \RuntimeException('The spreadsheet could not be read.');
        }

        return $xml;
    }

    private function xmlText(\SimpleXMLElement $element): string
    {
        return html_entity_decode(strip_tags($element->asXML() ?: ''), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /**
     * Zero-based column index from a cell reference such as "C12".
     */
    private function column(string $reference): int
    {
        $index = 0;
        foreach (str_split(preg_replace('/\d/', '', $reference)) as $letter) {
            $index = $index * 26 + (ord(strtoupper($letter)) - 64);
        }

        return $index - 1;
    }
}
