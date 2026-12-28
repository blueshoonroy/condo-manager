<?php

namespace Tests\Feature;

use App\Services\OfficeText;
use Tests\TestCase;
use ZipArchive;

class OfficeTextTest extends TestCase
{
    public function test_word_paragraphs_become_lines(): void
    {
        $document = $this->zip(['word/document.xml' => '<w:document xmlns:w="w"><w:body><w:p><w:r><w:t>Article 1</w:t></w:r></w:p><w:p><w:r><w:t>Dogs &amp; cats</w:t></w:r><w:r><w:tab/><w:t>allowed</w:t></w:r></w:p></w:body></w:document>']);

        $this->assertSame("Article 1\nDogs & cats allowed", (new OfficeText)->extract($document, OfficeText::WORD));
    }

    public function test_excel_sheets_become_tab_separated_rows(): void
    {
        $workbook = $this->zip([
            'xl/workbook.xml' => '<workbook xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="2025" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<Relationships><Relationship Id="rId1" Target="worksheets/sheet1.xml"/></Relationships>',
            'xl/sharedStrings.xml' => '<sst><si><t>Water</t></si><si><r><t>Elec</t></r><r><t>tricity</t></r></si></sst>',
            'xl/worksheets/sheet1.xml' => '<worksheet><sheetData><row r="1"><c r="A1" t="s"><v>0</v></c><c r="C1"><v>412.5</v></c></row><row r="2"><c r="A2" t="s"><v>1</v></c><c r="B2" t="inlineStr"><is><t>ComEd</t></is></c></row><row r="3"><c r="A3"/></row></sheetData></worksheet>',
        ]);

        $this->assertSame("Sheet: 2025\nWater\t\t412.5\nElectricity\tComEd", (new OfficeText)->extract($workbook, OfficeText::EXCEL));
    }

    public function test_powerpoint_slides_are_read_in_order(): void
    {
        $deck = $this->zip([
            'ppt/slides/slide10.xml' => '<p:sld xmlns:a="a" xmlns:p="p"><a:p><a:r><a:t>Last</a:t></a:r></a:p></p:sld>',
            'ppt/slides/slide2.xml' => '<p:sld xmlns:a="a" xmlns:p="p"><a:p><a:r><a:t>Budget</a:t></a:r></a:p></p:sld>',
        ]);

        $this->assertSame("Slide 2\nBudget\n\nSlide 10\nLast", (new OfficeText)->extract($deck, OfficeText::POWERPOINT));
    }

    public function test_files_that_are_not_office_documents_are_rejected(): void
    {
        $this->expectException(\RuntimeException::class);

        (new OfficeText)->extract('not a zip file', OfficeText::WORD);
    }

    /**
     * @param  array<string, string>  $files
     */
    private function zip(array $files): string
    {
        $path = tempnam(sys_get_temp_dir(), 'docx');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        foreach ($files as $name => $contents) {
            $zip->addFromString($name, $contents);
        }
        $zip->close();
        $contents = file_get_contents($path);
        unlink($path);

        return $contents;
    }
}
