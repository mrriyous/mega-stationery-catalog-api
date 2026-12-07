<?php

namespace App\Services;

use App\Models\Video;
use RuntimeException;
use XMLWriter;
use ZipArchive;

class CatalogExportWriter
{
    private const MAX_DATA_ROWS_PER_SHEET = 1048575;

    /** @param callable(int): void $onProgress */
    public function write(string $destination, int $maxVideoId, callable $onProgress): int
    {
        $archive = new ZipArchive;
        if ($archive->open($destination, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create catalog workbook.');
        }

        $sheetPaths = [];
        $writer = null;
        $sheetNumber = 0;
        $sheetRow = 0;
        $processed = 0;

        try {
            $startSheet = function () use (&$writer, &$sheetNumber, &$sheetRow, &$sheetPaths): void {
                if ($writer !== null) {
                    $writer->endElement();
                    $writer->endElement();
                    $writer->endDocument();
                    $writer->flush();
                }

                $sheetNumber++;
                $sheetRow = 1;
                $sheetPath = tempnam(sys_get_temp_dir(), 'catalog_sheet_');
                if ($sheetPath === false) {
                    throw new RuntimeException('Could not create catalog worksheet.');
                }
                $sheetPaths[] = $sheetPath;
                $writer = new XMLWriter;
                if (! $writer->openUri($sheetPath)) {
                    throw new RuntimeException('Could not open catalog worksheet.');
                }
                $writer->startDocument('1.0', 'UTF-8');
                $writer->startElement('worksheet');
                $writer->writeAttribute('xmlns', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                $writer->startElement('sheetData');
                $this->writeRow($writer, $sheetRow, [
                    'Kategori', 'Kode produk', 'Nama produk', 'Deskripsi', 'Harga normal', 'Harga grosir',
                ]);
            };

            $startSheet();
            Video::query()
                ->with('category:id,name')
                ->where('id', '<=', $maxVideoId)
                ->select(['id', 'category_id', 'product_code', 'product_name', 'description', 'normal_price', 'wholesale_price'])
                ->chunkById(250, function ($videos) use (&$writer, &$sheetRow, &$processed, $startSheet, $onProgress): void {
                    foreach ($videos as $video) {
                        if ($sheetRow >= self::MAX_DATA_ROWS_PER_SHEET + 1) {
                            $startSheet();
                        }
                        $sheetRow++;
                        $this->writeRow($writer, $sheetRow, [
                            $video->category?->name ?? '',
                            $video->product_code,
                            $video->product_name,
                            $video->description ?? '',
                            $video->normal_price,
                            $video->wholesale_price,
                        ]);
                        $processed++;
                    }
                    $onProgress($processed);
                });

            $writer->endElement();
            $writer->endElement();
            $writer->endDocument();
            $writer->flush();

            foreach ($sheetPaths as $index => $sheetPath) {
                if (! $archive->addFile($sheetPath, 'xl/worksheets/sheet'.($index + 1).'.xml')) {
                    throw new RuntimeException('Could not add catalog worksheet.');
                }
            }
            $this->addWorkbookFiles($archive, $sheetNumber);
            if (! $archive->close()) {
                throw new RuntimeException('Could not finish catalog workbook.');
            }

            return $processed;
        } finally {
            foreach ($sheetPaths as $sheetPath) {
                @unlink($sheetPath);
            }
        }
    }

    /** @param list<string> $values */
    private function writeRow(XMLWriter $writer, int $number, array $values): void
    {
        $writer->startElement('row');
        $writer->writeAttribute('r', (string) $number);
        foreach ($values as $index => $value) {
            $writer->startElement('c');
            $writer->writeAttribute('r', chr(65 + $index).$number);
            $writer->writeAttribute('t', 'inlineStr');
            $writer->startElement('is');
            $writer->startElement('t');
            $writer->writeAttribute('xml:space', 'preserve');
            $writer->text($value);
            $writer->endElement();
            $writer->endElement();
            $writer->endElement();
        }
        $writer->endElement();
    }

    private function addWorkbookFiles(ZipArchive $archive, int $sheetCount): void
    {
        $workbookSheets = '';
        $relationships = '';
        $sheetTypes = '';
        for ($number = 1; $number <= $sheetCount; $number++) {
            $workbookSheets .= '<sheet name="Katalog '.$number.'" sheetId="'.$number.'" r:id="rId'.$number.'"/>';
            $relationships .= '<Relationship Id="rId'.$number.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$number.'.xml"/>';
            $sheetTypes .= '<Override PartName="/xl/worksheets/sheet'.$number.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }

        $archive->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .$sheetTypes.'</Types>');
        $archive->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>');
        $archive->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets>'.$workbookSheets.'</sheets></workbook>');
        $archive->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .$relationships.'</Relationships>');
    }
}
