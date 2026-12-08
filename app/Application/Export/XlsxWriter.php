<?php

declare(strict_types=1);

namespace App\Application\Export;

/**
 * A tiny, dependency-free `.xlsx` writer.
 *
 * The project has no spreadsheet library (only DomPDF), and adding one would
 * mean a new composer package the deployment has to install. A workbook is a ZIP
 * of small XML files, so this writes exactly the parts Excel and LibreOffice
 * need: one or more worksheets of inline strings and numbers, a bold style for
 * headers, a frozen header row and column widths.
 *
 * Everything is stored uncompressed (`CM_STORE`), which keeps the file readable
 * to `unzip -p` and to the tests, and keeps the hand-rolled ZIP fallback simple:
 * `ZipArchive` is used when the extension is available, and the stored-entry
 * writer below covers builds without it.
 *
 * Numbers are written as numbers, so amounts stay summable in Excel instead of
 * arriving as text.
 */
final class XlsxWriter
{
    /** @var list<array{name: string, rows: list<array{cells: list<mixed>, bold: bool}>}> */
    private array $sheets = [];

    private int $active = 0;

    public function __construct(string $sheetName = 'Sheet1')
    {
        $this->addSheet($sheetName);
    }

    /** Start (or switch to) a worksheet; later rows go here. */
    public function addSheet(string $name): self
    {
        $name = trim($name) !== '' ? trim($name) : 'Sheet'.(count($this->sheets) + 1);
        // Excel refuses a sheet name longer than 31 characters or containing
        // : \ / ? * [ ].
        $name = mb_substr(trim(str_replace([':', '\\', '/', '?', '*', '[', ']'], ' ', $name)), 0, 31);

        $this->sheets[] = ['name' => $name, 'rows' => []];
        $this->active = count($this->sheets) - 1;

        return $this;
    }

    /** @param list<mixed> $cells */
    public function addRow(array $cells, bool $bold = false): self
    {
        $this->sheets[$this->active]['rows'][] = ['cells' => array_values($cells), 'bold' => $bold];

        return $this;
    }

    public function toString(): string
    {
        return $this->zip($this->parts());
    }

    /** @return array<string, string> */
    private function parts(): array
    {
        $parts = [
            '[Content_Types].xml' => $this->contentTypes(),
            '_rels/.rels' => $this->rootRels(),
            'xl/workbook.xml' => $this->workbook(),
            'xl/_rels/workbook.xml.rels' => $this->workbookRels(),
            'xl/styles.xml' => $this->styles(),
        ];

        foreach ($this->sheets as $index => $sheet) {
            $parts['xl/worksheets/sheet'.($index + 1).'.xml'] = $this->sheet($sheet['rows']);
        }

        return $parts;
    }

    /** @param list<array{cells: list<mixed>, bold: bool}> $rows */
    private function sheet(array $rows): string
    {
        $body = '';
        $rowNumber = 0;
        $maxColumns = 1;

        foreach ($rows as $row) {
            $rowNumber++;
            $maxColumns = max($maxColumns, count($row['cells']));
            $cells = '';

            foreach ($row['cells'] as $column => $value) {
                $reference = $this->columnLetters($column + 1).$rowNumber;
                $style = $row['bold'] ? ' s="1"' : '';

                if ($value === null || $value === '') {
                    $cells .= '<c r="'.$reference.'"'.$style.'/>';

                    continue;
                }

                if (is_int($value) || is_float($value)) {
                    $cells .= '<c r="'.$reference.'"'.$style.'><v>'.$this->number($value).'</v></c>';

                    continue;
                }

                $cells .= '<c r="'.$reference.'"'.$style.' t="inlineStr"><is><t xml:space="preserve">'
                    .$this->escape((string) $value).'</t></is></c>';
            }

            $body .= '<row r="'.$rowNumber.'">'.$cells.'</row>';
        }

        $columns = '<cols><col min="1" max="'.$maxColumns.'" width="20" customWidth="1"/></cols>';
        $pane = $rowNumber > 1
            ? '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>'
                .'<selection pane="bottomLeft" activeCell="A2" sqref="A2"/></sheetView></sheetViews>'
            : '<sheetViews><sheetView workbookViewId="0"/></sheetViews>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .$pane.$columns.'<sheetData>'.$body.'</sheetData></worksheet>';
    }

    private function contentTypes(): string
    {
        $overrides = '';

        foreach ($this->sheets as $index => $sheet) {
            $overrides .= '<Override PartName="/xl/worksheets/sheet'.($index + 1).'.xml"'
                .' ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .$overrides
            .'</Types>';
    }

    private function rootRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>';
    }

    private function workbook(): string
    {
        $sheets = '';
        $index = 0;

        foreach ($this->sheets as $sheet) {
            $index++;
            $sheets .= '<sheet name="'.$this->escape($sheet['name']).'" sheetId="'.$index.'" r:id="rId'.$index.'"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            .' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets>'.$sheets.'</sheets></workbook>';
    }

    private function workbookRels(): string
    {
        $rels = '';
        $index = 0;

        foreach ($this->sheets as $sheet) {
            $index++;
            $rels .= '<Relationship Id="rId'.$index.'"'
                .' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet"'
                .' Target="worksheets/sheet'.$index.'.xml"/>';
        }

        $rels .= '<Relationship Id="rId'.($index + 1).'"'
            .' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles"'
            .' Target="styles.xml"/>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .$rels.'</Relationships>';
    }

    /** Two cell formats: the default, and a bold one for header rows. */
    private function styles(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            .'<fills count="2"><fill><patternFill patternType="none"/></fill>'
            .'<fill><patternFill patternType="gray125"/></fill></fills>'
            .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs>'
            .'<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            .'</styleSheet>';
    }

    private function columnLetters(int $column): string
    {
        $letters = '';

        while ($column > 0) {
            $remainder = ($column - 1) % 26;
            $letters = chr(65 + $remainder).$letters;
            $column = intdiv($column - 1, 26);
        }

        return $letters;
    }

    /** Numbers reach Excel as numbers; floats keep up to six decimals. */
    private function number(int|float $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        $formatted = rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');

        return $formatted === '' || $formatted === '-' ? '0' : $formatted;
    }

    private function escape(string $value): string
    {
        // Excel rejects most C0 control characters in a cell.
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value) ?? $value;

        return htmlspecialchars(mb_substr($value, 0, 32767), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /** @param array<string, string> $files */
    private function zip(array $files): string
    {
        if (class_exists(\ZipArchive::class)) {
            return $this->zipArchive($files);
        }

        return $this->storedZip($files);
    }

    /** @param array<string, string> $files */
    private function zipArchive(array $files): string
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx');

        if ($path === false) {
            return $this->storedZip($files);
        }

        $zip = new \ZipArchive();

        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            return $this->storedZip($files);
        }

        foreach ($files as $name => $contents) {
            $zip->addFromString($name, $contents);
            // Stored, not deflated: the file stays greppable and the fallback
            // writer produces byte-comparable output.
            $zip->setCompressionName($name, \ZipArchive::CM_STORE);
        }

        $zip->close();
        $bytes = (string) file_get_contents($path);
        @unlink($path);

        return $bytes !== '' ? $bytes : $this->storedZip($files);
    }

    /**
     * A ZIP of stored entries, written by hand.
     *
     * Needed only when `ext-zip` is missing; the layout is the minimum the
     * format allows — local file headers, a central directory and the end
     * record, with no compression and no data descriptors.
     *
     * @param  array<string, string>  $files
     */
    private function storedZip(array $files): string
    {
        $local = '';
        $central = '';
        $entries = 0;

        foreach ($files as $name => $contents) {
            $crc = crc32($contents);
            $size = strlen($contents);
            $offset = strlen($local);

            $local .= "PK\x03\x04"
                .pack('vvvvv', 20, 0, 0, 0, 0)
                .pack('VVV', $crc, $size, $size)
                .pack('vv', strlen($name), 0)
                .$name
                .$contents;

            $central .= "PK\x01\x02"
                .pack('vvvvvv', 20, 20, 0, 0, 0, 0)
                .pack('VVV', $crc, $size, $size)
                .pack('vvvvv', strlen($name), 0, 0, 0, 0)
                .pack('VV', 32, $offset)
                .$name;

            $entries++;
        }

        $directorySize = strlen($central);
        $directoryOffset = strlen($local);

        return $local.$central
            ."PK\x05\x06"
            .pack('vvvv', 0, 0, $entries, $entries)
            .pack('VV', $directorySize, $directoryOffset)
            .pack('v', 0);
    }
}
