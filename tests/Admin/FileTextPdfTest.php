<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Process;
use Sunrice\Admin\Media\FileText;
use Sunrice\Admin\Media\FileTextUnavailable;

beforeEach(function () {
    FileText::$pdftotext = null;
    FileText::$processes = null;
});

afterEach(function () {
    FileText::$pdftotext = null;
    FileText::$processes = null;
});

function pdfFixture(string $name): string
{
    return __DIR__.'/Fixtures/pdf/'.$name;
}

/** A valid PDF with one page per line of text (Helvetica, uncompressed). */
function pdfWithPages(array $pages, string $trailerExtra = ''): string
{
    $objects = [1 => '<< /Type /Catalog /Pages 2 0 R >>', 3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>'];
    $kids = [];
    $n = 4;
    foreach ($pages as $line) {
        $content = 'BT /F1 12 Tf 20 160 Td ('.addcslashes($line, '()\\').') Tj ET';
        $kids[] = "{$n} 0 R";
        $objects[$n] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 200] /Resources << /Font << /F1 3 0 R >> >> /Contents '.($n + 1).' 0 R >>';
        $objects[$n + 1] = '<< /Length '.strlen($content)." >>\nstream\n{$content}\nendstream";
        $n += 2;
    }
    $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($pages).' >>';
    ksort($objects);
    $pdf = "%PDF-1.4\n";
    $offsets = [];
    foreach ($objects as $i => $body) {
        $offsets[] = strlen($pdf);
        $pdf .= "{$i} 0 obj\n{$body}\nendobj\n";
    }
    $xref = strlen($pdf);
    $pdf .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
    foreach ($offsets as $offset) {
        $pdf .= sprintf("%010d 00000 n \n", $offset);
    }
    $pdf .= 'trailer << /Size '.(count($objects) + 1)." /Root 1 0 R {$trailerExtra} >>\nstartxref\n{$xref}\n%%EOF\n";
    $path = tempnam(sys_get_temp_dir(), 'pdf');
    file_put_contents($path, $pdf);

    return $path;
}

function pdfError(string $path): string
{
    try {
        FileText::page($path, 'pdf', 0);
    } catch (FileTextUnavailable $e) {
        return $e->getMessage();
    }

    return '(no error)';
}

it('reads PDFs in PHP when this PHP may not start processes (proc_open disabled)', function () {
    FileText::$processes = false;
    Process::fake();

    $page = FileText::page(pdfFixture('one-page.pdf'), 'pdf', 0);
    expect($page['text'])->toBe("Furnishop price list\nAruna Dining Chair: Rp 1.250.000")
        ->and($page['unit'])->toBe('bytes')
        ->and($page['next'])->toBeNull();

    // Several pages (compressed streams), in order, a blank line between pages.
    expect(FileText::page(pdfFixture('three-pages.pdf'), 'pdf', 0)['text'])->toBe("Page one: Teak\n\nPage two: Rattan\n\nPage three: Oak");

    Process::assertNothingRan();
});

it('falls back to PHP when pdftotext is missing or fails to start', function () {
    FileText::$processes = true;
    FileText::$pdftotext = '';
    expect(FileText::page(pdfFixture('one-page.pdf'), 'pdf', 0)['text'])->toContain('Aruna Dining Chair');

    FileText::$pdftotext = '/nonexistent/pdftotext';
    Process::fake(['*' => fn () => throw new RuntimeException('proc_open(): disabled')]);
    expect(FileText::page(pdfFixture('three-pages.pdf'), 'pdf', 0)['text'])->toContain('Page three: Oak');

    Process::fake(['*' => Process::result(exitCode: 1)]);
    expect(FileText::page(pdfFixture('three-pages.pdf'), 'pdf', 0)['text'])->toContain('Page two: Rattan');
});

it('keeps pdftotext first when it can run', function () {
    FileText::$processes = true;
    FileText::$pdftotext = '/usr/bin/pdftotext-fake';
    Process::fake(['*' => Process::result(output: "  Laid out by poppler  \n")]);

    expect(FileText::page(pdfFixture('one-page.pdf'), 'pdf', 0)['text'])->toBe('Laid out by poppler');
    Process::assertRan(fn ($process) => $process->command[0] === '/usr/bin/pdftotext-fake');
});

it('gives the same clean messages for PDFs without text, damaged or protected ones', function () {
    FileText::$processes = false;

    expect(pdfError(pdfFixture('no-text.pdf')))->toBe('The PDF has no text to read (it may be scanned images).');

    $damaged = tempnam(sys_get_temp_dir(), 'pdf');
    file_put_contents($damaged, '%PDF-1.4 not really');
    expect(pdfError($damaged))->toBe('The PDF could not be read (damaged or protected).');

    $encrypted = pdfWithPages(['Secret'], '/Encrypt << /Filter /Standard /V 1 /R 2 /O <00> /U <00> /P -4 >> /ID [<00> <00>]');
    expect(pdfError($encrypted))->toBe('The PDF could not be read (damaged or protected).');

    @unlink($damaged);
    @unlink($encrypted);
});

it('caps the PHP parser: file size and pages', function () {
    FileText::$processes = false;

    $big = tempnam(sys_get_temp_dir(), 'pdf');
    $handle = fopen($big, 'w');
    fwrite($handle, "%PDF-1.4\n");
    ftruncate($handle, FileText::PDF_MAX_BYTES + 1);
    fclose($handle);
    expect(pdfError($big))->toContain('too large to read on this server (over 20 MB)');
    @unlink($big);

    $long = pdfWithPages(array_map(fn (int $i): string => "Page {$i}", range(1, FileText::PDF_MAX_PAGES + 2)));
    $text = FileText::page($long, 'pdf', 0)['text'];
    expect($text)->toContain('Page '.FileText::PDF_MAX_PAGES."\n")
        ->not->toContain('Page '.(FileText::PDF_MAX_PAGES + 1))
        ->toEndWith('[Only the first '.FileText::PDF_MAX_PAGES.' of '.(FileText::PDF_MAX_PAGES + 2).' pages were read.]');
    @unlink($long);
});
