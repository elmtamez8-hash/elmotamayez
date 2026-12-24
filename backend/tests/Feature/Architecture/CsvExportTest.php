<?php

declare(strict_types=1);

use App\Shared\Support\CsvCell;

it('keeps a hostile name inside its own cell and its own row', function (): void {
    $name = "Ali\\\",=1+1,\"\nforged,row";
    $handle = fopen('php://memory', 'w+');
    fputcsv($handle, [CsvCell::safe($name), 'next'], escape: '');
    rewind($handle);
    $written = (string) stream_get_contents($handle);

    expect(substr_count($written, "\n"))->toBe(1)
        ->and(str_getcsv(trim($written), escape: ''))->toBe(['Ali\\",=1+1," forged,row', 'next']);
});

it('writes no export with the escape that lets a quote through', function (): void {
    $calls = 0;

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path())) as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            foreach (file($file->getPathname()) ?: [] as $line) {
                if (str_contains($line, 'fputcsv($')) {
                    $calls++;
                    expect($line)->toContain("escape: ''");
                }
            }
        }
    }

    expect($calls)->toBeGreaterThan(0);
});
