<?php
/**
 * Purpose: Reads the text of a Word .docx invoice on the server: paragraphs become lines, table cells are separated by
 * tabs and table rows become lines, so the rule-based parser sees the same layout as a PDF text layer.
 *
 * Needs no PHP zip extension: a .docx is a ZIP file, and only word/document.xml is unpacked (stored or deflate),
 * with limits against oversized or crafted files.
 *
 * @author    Team 2 (Ingestion)
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);

/** The file is not a readable .docx; the message is safe to show. */
final class DocxReadException extends RuntimeException {}

final class DocxReader
{
    /** Largest word/document.xml accepted once unpacked: 8 MB. */
    public const MAX_XML_BYTES = 8 * 1024 * 1024;
    public const MIME = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    /** True when the bytes look like a .docx (a ZIP with word/document.xml). */
    public static function isDocx(string $bytes): bool
    {
        try {
            self::documentXml($bytes);
            return true;
        } catch (DocxReadException) {
            return false;
        }
    }

    /** @throws DocxReadException */
    public static function text(string $bytes): string
    {
        return self::xmlToText(self::documentXml($bytes));
    }

    /** Finds word/document.xml through the ZIP central directory and unpacks it. */
    private static function documentXml(string $bytes): string
    {
        if (!str_starts_with($bytes, "PK\x03\x04")) {
            throw new DocxReadException('This is not a Word (.docx) file.');
        }
        // End of central directory: the last 22 bytes, or up to 64 KB earlier when there is a ZIP comment.
        $end = strrpos(substr($bytes, -65557), "PK\x05\x06");
        if ($end === false) {
            throw new DocxReadException('The Word file is damaged (no ZIP directory).');
        }
        $end += max(0, strlen($bytes) - 65557);
        $record = unpack('vdisk/vstartDisk/ventriesHere/ventries/VdirSize/VdirOffset', substr($bytes, $end + 4, 16));
        if ($record === false || $record['dirOffset'] === 0xFFFFFFFF || $record['dirOffset'] >= strlen($bytes)) {
            throw new DocxReadException('The Word file is damaged or too large.');
        }
        $position = $record['dirOffset'];
        for ($index = 0; $index < min($record['entries'], 10000); $index++) {
            if (substr($bytes, $position, 4) !== "PK\x01\x02") {
                throw new DocxReadException('The Word file is damaged (bad ZIP directory).');
            }
            $entry = unpack('vmadeBy/vneeded/vflags/vmethod/vtime/vdate/Vcrc/Vcompressed/Vsize/vnameLength/vextraLength/vcommentLength/vdisk/vinternal/Vexternal/Voffset', substr($bytes, $position + 4, 42));
            $name = substr($bytes, $position + 46, $entry['nameLength']);
            $position += 46 + $entry['nameLength'] + $entry['extraLength'] + $entry['commentLength'];
            if ($name !== 'word/document.xml') {
                continue;
            }
            if ($entry['flags'] & 1) {
                throw new DocxReadException('The Word file is password-protected. Upload an unprotected copy.');
            }
            if ($entry['size'] > self::MAX_XML_BYTES || $entry['compressed'] === 0xFFFFFFFF) {
                throw new DocxReadException('The Word file is too large to read.');
            }
            $local = unpack('Vsignature/vneeded/vflags/vmethod/vtime/vdate/Vcrc/Vcompressed/Vsize/vnameLength/vextraLength', substr($bytes, $entry['offset'], 30));
            if ($local === false || $local['signature'] !== 0x04034b50) {
                throw new DocxReadException('The Word file is damaged (bad ZIP entry).');
            }
            $data = substr($bytes, $entry['offset'] + 30 + $local['nameLength'] + $local['extraLength'], $entry['compressed']);
            $xml = match ($entry['method']) {
                0 => $data,
                8 => @gzinflate($data, self::MAX_XML_BYTES),
                default => throw new DocxReadException('The Word file uses an unsupported compression.'),
            };
            if (!is_string($xml) || strlen($xml) !== $entry['size'] || crc32($xml) !== $entry['crc']) {
                throw new DocxReadException('The Word file is damaged (could not unpack the text).');
            }
            return $xml;
        }
        throw new DocxReadException('This is not a Word (.docx) file (no document text found).');
    }

    /** Walks the WordprocessingML tags in order; no XML parser, so no entity or network loading is possible. */
    private static function xmlToText(string $xml): string
    {
        if (!preg_match_all('#<(/?)w:(p|t|tab|br|cr|tc|tr|tbl)\b[^>]*?(/?)>|([^<]+)|<[^>]*>#s', $xml, $tokens, PREG_SET_ORDER)) {
            return '';
        }
        $text = '';
        $inText = false;
        $cellStarted = false;
        foreach ($tokens as $token) {
            if (isset($token[4]) && $token[4] !== '') {
                if ($inText) {
                    $text .= html_entity_decode($token[4], ENT_QUOTES | ENT_XML1, 'UTF-8');
                }
                continue;
            }
            $closing = ($token[1] ?? '') === '/';
            $selfClosing = ($token[3] ?? '') === '/';
            switch ($token[2] ?? '') {
                case 't':
                    $inText = !$closing && !$selfClosing;
                    break;
                case 'tab':
                    $text .= "\t";
                    break;
                case 'br':
                case 'cr':
                    $text .= "\n";
                    break;
                case 'tc':
                    if (!$closing) {
                        // Cells of a row stay on one line, separated by tabs.
                        $text = $cellStarted ? rtrim($text, "\n") . "\t" : $text;
                        $cellStarted = true;
                    }
                    break;
                case 'tr':
                    $cellStarted = false;
                    if ($closing) {
                        $text = rtrim($text, "\t\n") . "\n";
                    }
                    break;
                case 'p':
                    if ($closing) {
                        $text .= "\n";
                    }
                    break;
            }
        }
        $text = (string) preg_replace("/[ \t]+\n/", "\n", $text);
        return trim((string) preg_replace("/\n{3,}/", "\n\n", $text));
    }
}
