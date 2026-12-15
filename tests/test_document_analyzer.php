<?php
/**
 * FactScan AI - End-to-End Verification for Document Analyzer Pipeline
 * Tests TXT, DOCX, compressed FlateDecode PDF, XMP/Content-Credentials gibberish rejection, and corrupt binary handling.
 */

require_once __DIR__ . "/../python file/factcheck_engine.php";

$passed = 0;
$failed = 0;

function assertTrue(bool $cond, string $label, string $detail = ""): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        fwrite(STDERR, "[FAIL] {$label}" . ($detail !== "" ? " ({$detail})" : "") . "\n");
    }
}

$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "factscan_doc_test_" . uniqid();
@mkdir($tmpDir, 0777, true);
$createdFiles = [];

try {
    // 1. Plain TXT UTF-8 test
    $txtFile = $tmpDir . DIRECTORY_SEPARATOR . "report.txt";
    file_put_contents($txtFile, "\xEF\xBB\xBFWorld Health Organization announced new measles immunization targets across South Asia in 2026.");
    $createdFiles[] = $txtFile;
    $txtRes = FactCheckEngine::extractDocumentDetails($txtFile, "report.txt");
    assertTrue($txtRes["success"] === true && strpos($txtRes["text"], "World Health Organization") !== false, "TXT UTF-8 extraction preserves clean prose", json_encode($txtRes));

    // 2. DOCX XML paragraph/table separation test (no glued words)
    $docxFile = $tmpDir . DIRECTORY_SEPARATOR . "article.docx";
    if (class_exists("ZipArchive")) {
        $zip = new ZipArchive();
        $zip->open($docxFile, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $xml = '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
            . '<w:p><w:r><w:t>NASA</w:t></w:r></w:p><w:p><w:r><w:t>James Webb Space Telescope</w:t></w:r></w:p>'
            . '<w:tbl><w:tr><w:tc><w:p><w:r><w:t>confirms exoplanet</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>atmospheric water vapor detection.</w:t></w:r></w:p></w:tc></w:tr></w:tbl>'
            . '</w:body></w:document>';
        $zip->addFromString("word/document.xml", $xml);
        $zip->close();
        $createdFiles[] = $docxFile;

        $docxRes = FactCheckEngine::extractDocumentDetails($docxFile, "article.docx");
        assertTrue(
            $docxRes["success"] === true
            && strpos($docxRes["text"], "NASA\nJames Webb Space Telescope") !== false
            && strpos($docxRes["text"], "confirms exoplanet\natmospheric water vapor") !== false,
            "DOCX XML preserves spaces/newlines across paragraphs & table cells",
            json_encode($docxRes)
        );
    }

    // 3. Compressed FlateDecode PDF containing BOTH a real BT/ET text stream AND an uncompressed XMP Content Credentials stream
    $contentOps = "BT\n/F1 12 Tf\n72 720 Td\n(Reserve Bank of India maintained steady policy repo rates for inflation stability.) Tj\nET\n";
    $compressedStream = gzcompress($contentOps);
    $xmpPacket = "<x:xmpmeta xmlns:x=\"adobe:ns:meta/\">opensource 4I.hY1?,kq ru2?. T95EZ opensource Content Credentials Content Credentials</x:xmpmeta>";
    $pdfCompressed = "%PDF-1.7\n1 0 obj\n<< /Length " . strlen($xmpPacket) . " >>\nstream\n" . $xmpPacket . "\nendstream\nendobj\n"
        . "2 0 obj\n<< /Filter /FlateDecode /Length " . strlen($compressedStream) . " >>\nstream\n" . $compressedStream . "\nendstream\nendobj\n%%EOF";
    $pdfGoodFile = $tmpDir . DIRECTORY_SEPARATOR . "valid_flate.pdf";
    file_put_contents($pdfGoodFile, $pdfCompressed);
    $createdFiles[] = $pdfGoodFile;

    $pdfGoodRes = FactCheckEngine::extractDocumentDetails($pdfGoodFile, "valid_flate.pdf");
    assertTrue(
        $pdfGoodRes["success"] === true
        && strpos($pdfGoodRes["text"], "Reserve Bank of India maintained steady policy repo rates") !== false
        && stripos($pdfGoodRes["text"], "Content Credentials") === false
        && strpos($pdfGoodRes["text"], "4I.hY1") === false,
        "FlateDecode PDF decodes real prose while skipping XMP/Content Credentials noise",
        json_encode($pdfGoodRes)
    );

    // 4. Simulated Canva/Scanned PDF with ONLY XMP Content Credentials + compressed font noise (must trigger multimodal fallback, NEVER return gibberish!)
    $scannedPdfRaw = "%PDF-1.7\n1 0 obj\n<< /Type /Catalog >>\nendobj\n2 0 obj\n<< /Length 200 >>\nstream\n"
        . "(opensource 4I.hY1?,kq ru2?. T95EZ opensource Content Credentials Content Credentials)\n"
        . "endstream\nendobj\n%%EOF";
    $pdfScannedFile = $tmpDir . DIRECTORY_SEPARATOR . "scanned_c2pa.pdf";
    file_put_contents($pdfScannedFile, $scannedPdfRaw);
    $createdFiles[] = $pdfScannedFile;

    $pdfScannedRes = FactCheckEngine::extractDocumentDetails($pdfScannedFile, "scanned_c2pa.pdf");
    assertTrue(
        $pdfScannedRes["success"] === false
        && $pdfScannedRes["text"] === ""
        && $pdfScannedRes["isPdf"] === true
        && $pdfScannedRes["needsMultimodalFallback"] === true,
        "XMP/C2PA Content-Credentials-only PDF cleanly triggers multimodal fallback instead of returning gibberish",
        json_encode($pdfScannedRes)
    );

    // 5. Corrupted binary DOCX rejects cleanly instead of dumping ZIP binary headers
    $corruptDocx = $tmpDir . DIRECTORY_SEPARATOR . "corrupt.docx";
    file_put_contents($corruptDocx, "PK\x03\x04\x14\x00\x00\x00\x08\x00GARBAGE_ZIP_BINARY_DATA");
    $createdFiles[] = $corruptDocx;
    $corruptRes = FactCheckEngine::extractDocumentDetails($corruptDocx, "corrupt.docx");
    assertTrue(
        $corruptRes["success"] === false && $corruptRes["text"] === "" && $corruptRes["needsMultimodalFallback"] === false,
        "Corrupted DOCX fails cleanly without dumping ZIP binary",
        json_encode($corruptRes)
    );
} finally {
    foreach ($createdFiles as $f) {
        @unlink($f);
    }
    @rmdir($tmpDir);
}

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
