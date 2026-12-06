<?php

namespace App\Services;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use Throwable;
use ZipArchive;

class XlsxWorkbook
{
    private const DATA_ROW = 6;

    /**
     * @param  array<string, iterable<list<string|int|float|DateTimeInterface|null>>>  $sheets
     */
    public function write(string $template, array $sheets): string
    {
        $path = tempnam(sys_get_temp_dir(), 'pembukuan-');
        if ($path === false) {
            throw new RuntimeException('Could not create the workbook file.');
        }

        $archive = new ZipArchive;
        $files = [];
        $opened = false;

        try {
            if (! copy($template, $path) || $archive->open($path) !== true) {
                throw new RuntimeException('Could not open the workbook template.');
            }
            $opened = true;

            $workbook = $this->xml($archive, 'xl/workbook.xml');
            $worksheetNames = $workbook->query('//s:sheets/s:sheet/@name');
            $names = [];
            foreach ($worksheetNames as $name) {
                $names[] = $name->nodeValue;
            }
            if (array_keys($sheets) !== $names) {
                throw new RuntimeException('Workbook sheets do not match the template.');
            }

            foreach ($names as $index => $name) {
                $entry = 'xl/worksheets/sheet'.($index + 1).'.xml';
                $file = tmpfile();
                if ($file === false) {
                    throw new RuntimeException('Could not create the worksheet file.');
                }
                $files[] = $file;
                $this->writeSheet($this->xml($archive, $entry), $sheets[$name], $file, $index !== 0);
                if (! fflush($file) || ! $archive->addFile(stream_get_meta_data($file)['uri'], $entry)) {
                    throw new RuntimeException('Could not add the worksheet to the workbook.');
                }
            }

            $opened = false;
            if (! $archive->close()) {
                throw new RuntimeException('Could not save the workbook.');
            }

            return $path;
        } catch (Throwable $exception) {
            if ($opened) {
                $archive->unchangeAll();
                $archive->close();
            }
            unlink($path);

            throw $exception;
        } finally {
            foreach ($files as $file) {
                fclose($file);
            }
        }
    }

    /**
     * @param  iterable<list<string|int|float|DateTimeInterface|null>>  $rows
     * @param  resource  $file
     */
    private function writeSheet(DOMXPath $xpath, iterable $rows, $file, bool $filter): void
    {
        $prototype = $xpath->query('//s:sheetData/s:row[@r="'.self::DATA_ROW.'"]')->item(0);
        if ($prototype === null) {
            throw new RuntimeException('Workbook template has no row to copy.');
        }
        $columns = [];
        foreach ($xpath->query('s:c', $prototype) as $cell) {
            /** @var DOMElement $cell */
            $columns[rtrim($cell->getAttribute('r'), '0123456789')] = $cell->getAttribute('s') ?: '0';
        }
        $prototype->parentNode->removeChild($prototype);
        [$opening, $closing] = explode('</x:sheetData>', $xpath->document->saveXML(), 2);

        $this->writeBytes($file, $opening);
        $rowNumber = self::DATA_ROW;
        foreach ($rows as $row) {
            if ($rowNumber > 1048576 || count($row) !== count($columns)) {
                throw new RuntimeException('Worksheet rows exceed the Excel limit or do not match the template.');
            }
            $cells = '';
            foreach (array_keys($columns) as $index => $column) {
                if ($row[$index] !== null) {
                    $cells .= $this->cell($column.$rowNumber, $columns[$column], $row[$index]);
                }
            }
            $this->writeBytes($file, '<x:row r="'.$rowNumber.'">'.$cells.'</x:row>');
            $rowNumber++;
        }

        $autoFilter = $filter && $rowNumber > self::DATA_ROW
            ? '<x:autoFilter ref="B5:'.array_key_last($columns).($rowNumber - 1).'"/>'
            : '';
        $this->writeBytes($file, '</x:sheetData>'.$autoFilter.$closing);
    }

    private function xml(ZipArchive $archive, string $entry): DOMXPath
    {
        $contents = $archive->getFromName($entry);
        $document = new DOMDocument;
        if ($contents === false || ! $document->loadXML($contents, LIBXML_NONET)) {
            throw new RuntimeException('Invalid workbook template.');
        }
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');

        return $xpath;
    }

    private function cell(string $address, string $style, string|int|float|DateTimeInterface $value): string
    {
        if ($value instanceof DateTimeInterface) {
            $localTime = new DateTimeImmutable($value->format('Y-m-d H:i:s'), new DateTimeZone('UTC'));
            $value = $localTime->getTimestamp() / 86400 + 25569;
        }

        $open = '<x:c r="'.$address.'" s="'.$style.'"';
        if (is_float($value) || (is_int($value) && abs($value) < 1e15)) {
            return $open.'><x:v>'.$value.'</x:v></x:c>';
        }

        // Inline strings preserve identifiers and prevent user text from becoming a formula.
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string) $value);
        $text = preg_replace('/_(?=x[0-9a-f]{4}_)/i', '_x005F_', $text);
        $text = htmlspecialchars($text, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8');

        return $open.' t="inlineStr"><x:is><x:t xml:space="preserve">'.$text.'</x:t></x:is></x:c>';
    }

    /** @param resource $file */
    private function writeBytes($file, string $bytes): void
    {
        if (fwrite($file, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Could not write the worksheet.');
        }
    }
}
