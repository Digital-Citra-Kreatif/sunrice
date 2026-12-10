<?php

declare(strict_types=1);

namespace Sunrice\Admin\Media;

use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use PrinsFrank\PdfParser\PdfParser;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;
use XMLReader;
use ZipArchive;

/**
 * The text in a file, a page at a time, for AI agents (read_media):
 * plain text, Markdown, JSON, HTML and XML as they are; CSV and each
 * Excel sheet (.xlsx) as CSV rows; a Word document's (.docx) text; a PDF's
 * text. Office files are zipped XML. PDFs go through poppler's pdftotext
 * when the server has it and may run it (better layout), else through a
 * PHP parser (prinsfrank/pdfparser), within the PDF_* limits: so PDFs read
 * on hosts whose PHP disables proc_open (RunCloud and most shared hosting).
 *
 * Used by read_media and by plugins (sunrice/ai-assistant attachments).
 *
 * @api
 */
final class FileText
{
    /** At most this much text per page. */
    public const BYTES = 200_000;

    /** At most this many rows per page (CSV, Excel). */
    public const ROWS = 2000;

    public const TEXT = ['txt', 'text', 'md', 'markdown', 'json', 'html', 'htm', 'xml', 'svg', 'log', 'yml', 'yaml', 'ics', 'vtt', 'srt'];

    public const ROW_TYPES = ['csv', 'tsv', 'xlsx'];

    /** A zipped part bigger than this when unpacked isn't read (zip bombs). */
    private const MAX_PART = 64 * 1024 * 1024;

    private const NO_TEXT = 'The PDF has no text to read (it may be scanned images).';

    private const DAMAGED = 'The PDF could not be read (damaged or protected).';

    /** The PHP PDF parser reads files up to this size (it holds the file in memory). */
    public const PDF_MAX_BYTES = 20 * 1024 * 1024;

    /** The PHP PDF parser reads at most this many pages. */
    public const PDF_MAX_PAGES = 300;

    /** The PHP PDF parser stops after this many seconds (pages read so far are kept). */
    public const PDF_SECONDS = 20;

    /** Overridable in tests; null finds it on the PATH, '' means "not installed". */
    public static ?string $pdftotext = null;

    /** Overridable in tests; null asks PHP whether proc_open may run (disable_functions). */
    public static ?bool $processes = null;

    public static function readable(string $extension): bool
    {
        return in_array($extension, [...self::TEXT, ...self::ROW_TYPES, 'docx', 'pdf'], true);
    }

    /**
     * One page of the file's text from $offset (bytes for text, rows for
     * CSV and Excel).
     *
     * @return array{text: string, unit: 'bytes'|'rows', from: int, to: int, total: int|null, next: int|null}
     *
     * @throws FileTextUnavailable
     */
    public static function page(string $path, string $extension, int $offset): array
    {
        $offset = max(0, $offset);
        if (in_array($extension, self::ROW_TYPES, true)) {
            $rows = $extension === 'xlsx' ? self::xlsxRows($path) : self::csvRows($path, $extension === 'tsv' ? "\t" : ',');

            return self::rowsPage($rows, $offset);
        }
        $text = match (true) {
            $extension === 'docx' => self::docx($path),
            $extension === 'pdf' => self::pdf($path),
            default => (string) file_get_contents($path),
        };
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }
        $total = strlen($text);
        $chunk = mb_strcut($text, $offset, self::BYTES, 'UTF-8');
        // mb_strcut starts at a character boundary at or before $offset.
        $from = $offset >= $total ? $total : $total - strlen(mb_strcut($text, $offset, $total, 'UTF-8'));
        $to = $from + strlen($chunk);

        return ['text' => $chunk, 'unit' => 'bytes', 'from' => $from, 'to' => $to, 'total' => $total, 'next' => $to < $total ? $to : null];
    }

    /**
     * @param  iterable<int, string>  $rows  each a CSV line, or "## Sheet: name" before a sheet's rows
     * @return array{text: string, unit: 'rows', from: int, to: int, total: int, next: int|null}
     */
    private static function rowsPage(iterable $rows, int $offset): array
    {
        $lines = [];
        $bytes = 0;
        $index = 0;
        $end = null;
        $sheet = null;
        foreach ($rows as $line) {
            if (str_starts_with($line, '## Sheet: ')) {
                $sheet = $line;
                if ($index >= $offset && $end === null) {
                    $lines[] = $line;
                }

                continue;
            }
            if ($index >= $offset && $end === null) {
                if ($lines === [] && $sheet !== null) {
                    $lines[] = $sheet;
                }
                if ($index - $offset >= self::ROWS || ($bytes + strlen($line) > self::BYTES && $index > $offset)) {
                    $end = $index;
                } else {
                    $lines[] = $line;
                    $bytes += strlen($line) + 1;
                }
            }
            $index++;
        }
        $to = $end ?? $index;

        return ['text' => implode("\n", $lines), 'unit' => 'rows', 'from' => min($offset, $index), 'to' => $to, 'total' => $index, 'next' => $end];
    }

    /** @return \Generator<int, string> */
    private static function csvRows(string $path, string $separator): \Generator
    {
        $handle = fopen($path, 'r');
        if ($handle === false) {
            throw new FileTextUnavailable('The file could not be opened.');
        }
        try {
            $first = true;
            while (($row = fgetcsv($handle, null, $separator, '"', '')) !== false) {
                if ($first && isset($row[0])) {
                    $row[0] = (string) preg_replace('/^\xEF\xBB\xBF/', '', $row[0]);
                }
                $first = false;
                yield self::csvLine(array_map(fn ($cell): string => (string) $cell, $row));
            }
        } finally {
            fclose($handle);
        }
    }

    /** @param  list<string>  $cells */
    private static function csvLine(array $cells): string
    {
        $handle = fopen('php://memory', 'r+');
        if ($handle === false) {
            return implode(',', $cells);
        }
        fputcsv($handle, $cells, ',', '"', '');
        rewind($handle);
        $line = (string) stream_get_contents($handle);
        fclose($handle);
        $line = rtrim($line, "\n");

        return mb_check_encoding($line, 'UTF-8') ? $line : mb_convert_encoding($line, 'UTF-8', 'Windows-1252');
    }

    /**
     * Every sheet's rows as CSV lines, each sheet after a "## Sheet: name" line.
     *
     * @return \Generator<int, string>
     */
    private static function xlsxRows(string $path): \Generator
    {
        $zip = self::zip($path);
        try {
            $strings = [];
            $shared = self::part($zip, 'xl/sharedStrings.xml', false);
            if ($shared !== null) {
                $reader = self::xml($shared);
                $current = null;
                while ($reader->read()) {
                    if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'si') {
                        $current = '';
                    } elseif ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 't' && $current !== null) {
                        $current .= $reader->readString();
                    } elseif ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'si') {
                        $strings[] = (string) $current;
                        $current = null;
                    }
                }
                $reader->close();
            }

            foreach (self::sheets($zip) as $name => $part) {
                yield "## Sheet: {$name}";
                $xml = self::part($zip, $part, false);
                if ($xml === null) {
                    continue;
                }
                $reader = self::xml($xml);
                $row = null;
                $type = '';
                $column = 0;
                while ($reader->read()) {
                    if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'row') {
                        $row = [];
                        if ($reader->isEmptyElement) {
                            $row = null;
                        }
                    } elseif ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'c' && $row !== null) {
                        $type = (string) $reader->getAttribute('t');
                        $ref = (string) $reader->getAttribute('r');
                        $column = $ref !== '' ? self::column($ref) : count($row);
                        $row[$column] ??= '';
                    } elseif ($reader->nodeType === XMLReader::ELEMENT && in_array($reader->localName, ['v', 't'], true) && $row !== null) {
                        $value = $reader->readString();
                        if ($reader->localName === 'v' && $type === 's') {
                            $value = $strings[(int) $value] ?? '';
                        } elseif ($type === 'b') {
                            $value = $value === '1' ? 'TRUE' : 'FALSE';
                        }
                        $row[$column] = ($row[$column] ?? '').$value;
                    } elseif ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'row' && $row !== null) {
                        $cells = [];
                        $last = $row === [] ? -1 : max(array_keys($row));
                        for ($i = 0; $i <= $last; $i++) {
                            $cells[] = $row[$i] ?? '';
                        }
                        yield self::csvLine($cells);
                        $row = null;
                    }
                }
                $reader->close();
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * The workbook's sheets in order: name => part path.
     *
     * @return array<string, string>
     */
    private static function sheets(ZipArchive $zip): array
    {
        $targets = [];
        $rels = self::part($zip, 'xl/_rels/workbook.xml.rels', false);
        if ($rels !== null) {
            $reader = self::xml($rels);
            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'Relationship') {
                    $target = (string) $reader->getAttribute('Target');
                    $targets[(string) $reader->getAttribute('Id')] = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/'.$target;
                }
            }
            $reader->close();
        }
        $sheets = [];
        $reader = self::xml((string) self::part($zip, 'xl/workbook.xml', true));
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'sheet') {
                $id = $reader->getAttributeNs('id', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships') ?? '';
                $name = (string) $reader->getAttribute('name');
                $sheets[$name] = $targets[$id] ?? 'xl/worksheets/sheet'.(count($sheets) + 1).'.xml';
            }
        }
        $reader->close();

        return $sheets;
    }

    /** "AB12" → 27 (zero-based column). */
    private static function column(string $ref): int
    {
        $letters = (string) preg_replace('/[^A-Z]/', '', strtoupper($ref));
        $n = 0;
        foreach (str_split($letters) as $letter) {
            $n = $n * 26 + (ord($letter) - 64);
        }

        return max(0, min($n - 1, 16383));
    }

    private static function docx(string $path): string
    {
        $zip = self::zip($path);
        try {
            $reader = self::xml((string) self::part($zip, 'word/document.xml', true));
        } finally {
            $zip->close();
        }
        $text = '';
        while ($reader->read()) {
            $name = $reader->localName;
            if ($reader->nodeType === XMLReader::ELEMENT) {
                match ($name) {
                    't' => $text .= $reader->readString(),
                    'tab' => $text .= "\t",
                    'br', 'cr' => $text .= "\n",
                    default => null,
                };
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
                match ($name) {
                    'p', 'tr' => $text .= "\n",
                    'tc' => $text .= "\t",
                    default => null,
                };
            }
        }
        $reader->close();

        return trim((string) preg_replace("/\n{3,}/", "\n\n", $text));
    }

    private static function pdf(string $path): string
    {
        $binary = self::processesAllowed() ? (self::$pdftotext ?? (new ExecutableFinder)->find('pdftotext')) : null;
        if ($binary !== null && $binary !== '') {
            try {
                $result = Process::timeout(60)->run([$binary, '-enc', 'UTF-8', '-layout', $path, '-']);
                if ($result->successful()) {
                    $text = trim($result->output());
                    if ($text === '') {
                        throw new FileTextUnavailable(self::NO_TEXT);
                    }

                    return $text;
                }
            } catch (ProcessTimedOutException) {
                throw new FileTextUnavailable('Reading the PDF took too long.');
            } catch (FileTextUnavailable $e) {
                throw $e;
            } catch (Throwable) {
                // pdftotext couldn't start (proc_open blocked, binary gone): read it in PHP.
            }
        }

        return self::pdfInPhp($path);
    }

    /** The PDF's text through the PHP parser, page by page within the PDF_* limits. */
    private static function pdfInPhp(string $path): string
    {
        $size = @filesize($path);
        if ($size === false) {
            throw new FileTextUnavailable('The file could not be opened.');
        }
        if ($size > self::PDF_MAX_BYTES) {
            throw new FileTextUnavailable('The PDF is too large to read on this server (over '.intdiv(self::PDF_MAX_BYTES, 1024 * 1024).' MB). Ask the user to paste the text or send a smaller file.');
        }
        $deadline = microtime(true) + self::PDF_SECONDS;
        $memoryLimit = self::memoryLimit();
        $parts = [];
        $note = null;
        try {
            $document = (new PdfParser)->parseFile($path);
            if ($document->getEncryptDictionary() !== null) {
                throw new FileTextUnavailable(self::DAMAGED);
            }
            $count = $document->getNumberOfPages();
            for ($number = 1; $number <= min($count, self::PDF_MAX_PAGES); $number++) {
                if (microtime(true) > $deadline || ($memoryLimit !== null && memory_get_usage() > $memoryLimit * 0.8)) {
                    if ($parts === []) {
                        throw new FileTextUnavailable('Reading the PDF took too long.');
                    }
                    $note = '[Only the first '.($number - 1).' of '.$count.' pages could be read here.]';
                    break;
                }
                $parts[] = trim($document->getPage($number)?->getText() ?? '');
            }
            if ($note === null && $count > self::PDF_MAX_PAGES) {
                $note = '[Only the first '.self::PDF_MAX_PAGES.' of '.$count.' pages were read.]';
            }
        } catch (FileTextUnavailable $e) {
            throw $e;
        } catch (Throwable) {
            throw new FileTextUnavailable(self::DAMAGED);
        }
        $text = trim(implode("\n\n", array_filter($parts, fn (string $part): bool => $part !== '')));
        if ($text === '') {
            throw new FileTextUnavailable(self::NO_TEXT);
        }

        return $note === null ? $text : $text."\n\n".$note;
    }

    /** Whether this PHP may start processes: proc_open isn't in disable_functions. */
    private static function processesAllowed(): bool
    {
        if (self::$processes !== null) {
            return self::$processes;
        }
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));

        return function_exists('proc_open') && ! in_array('proc_open', $disabled, true);
    }

    /** PHP's memory_limit in bytes; null when unlimited. */
    private static function memoryLimit(): ?int
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));

        return $limit > 0 ? $limit : null;
    }

    private static function zip(string $path): ZipArchive
    {
        if (! class_exists(ZipArchive::class)) {
            throw new FileTextUnavailable('This server can\'t open Office files: PHP\'s zip extension is missing.');
        }
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new FileTextUnavailable('The file isn\'t a valid Office document (it can\'t be unzipped).');
        }

        return $zip;
    }

    private static function part(ZipArchive $zip, string $name, bool $required): ?string
    {
        $stat = $zip->statName($name);
        if ($stat === false) {
            if ($required) {
                throw new FileTextUnavailable('The file isn\'t a valid Office document (no '.$name.').');
            }

            return null;
        }
        if ($stat['size'] > self::MAX_PART) {
            throw new FileTextUnavailable('The document is too large to read.');
        }
        $contents = $zip->getFromName($name);

        return $contents === false ? null : $contents;
    }

    private static function xml(string $xml): XMLReader
    {
        $reader = XMLReader::XML($xml, null, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);
        if (! $reader instanceof XMLReader) {
            throw new FileTextUnavailable('The document could not be read.');
        }

        return $reader;
    }
}
