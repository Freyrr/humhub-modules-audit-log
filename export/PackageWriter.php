<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\gdprTools\export;

use humhub\helpers\Html;
use RuntimeException;
use Yii;
use ZipArchive;

/**
 * Writes the package of an export: a ZIP with
 *
 * - data/*.json — the machine-readable files the GDPR asks for
 *   ("structured, commonly used and machine-readable format", art. 20);
 * - files/ — the binary files the user uploaded;
 * - index.html — the human-readable summary, written last: what every
 *   section contains, and which sections are missing and why.
 *
 * Memory stays flat whatever the size of the account: a list is written
 * row by row (begin(), row(), end()) to a part file next to the package,
 * which ZipArchive reads when the package is closed. The users with the
 * most data are the ones who need the export most; holding a section in
 * memory would make exactly them fail.
 */
class PackageWriter
{
    private ZipArchive $zip;

    /** @var array<string, array{label: string, files: string[], count: int, note: string, failed: bool}> */
    private array $sections = [];

    private ?string $current = null;

    /** @var array{handle: resource, temp: string, file: string, count: int}|null the list being written */
    private ?array $stream = null;

    /** @var string[] part files, deleted when the package is closed */
    private array $parts = [];

    public function __construct(private string $path)
    {
        $this->zip = new ZipArchive();
        if ($this->zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot create the package ' . basename($path));
        }
    }

    /**
     * Starts a section: what follows (json(), file()) belongs to it.
     */
    public function section(string $id, string $label): void
    {
        $this->current = $id;
        $this->sections[$id] ??= ['label' => $label, 'files' => [], 'count' => 0, 'note' => '', 'failed' => false];
    }

    /**
     * Adds a JSON file of the current section. $rows is a list of records:
     * its length is the count shown in the index.
     */
    public function json(string $name, array $rows): void
    {
        if (array_is_list($rows)) {
            $this->begin($name);
            foreach ($rows as $row) {
                $this->row($row);
            }
            $this->end();

            return;
        }
        $file = 'data/' . self::safeName($name) . '.json';
        $this->zip->addFromString($file, self::encode($rows));
        $this->added($file, 1);
    }

    /**
     * Starts a JSON list of the current section, written row by row: for
     * the sections that grow with the activity of the user.
     */
    public function begin(string $name): void
    {
        $this->end();
        // Next to the package: the private directory of the exports.
        $temp = tempnam(dirname($this->path), 'part-');
        $handle = $temp === false ? false : fopen($temp, 'wb');
        if ($handle === false) {
            throw new RuntimeException('Cannot write a part of the package ' . basename($this->path));
        }
        $this->parts[] = $temp;
        fwrite($handle, '[');
        $this->stream = ['handle' => $handle, 'temp' => $temp, 'file' => 'data/' . self::safeName($name) . '.json', 'count' => 0];
    }

    /**
     * One record of the list started by begin(). The file is the same as
     * json_encode() of the whole list with JSON_PRETTY_PRINT would give.
     */
    public function row(array $row): void
    {
        if ($this->stream === null) {
            throw new RuntimeException('row() without begin()');
        }
        $json = '    ' . str_replace("\n", "\n    ", self::encode($row));
        if (fwrite($this->stream['handle'], ($this->stream['count'] === 0 ? "\n" : ",\n") . $json) === false) {
            throw new RuntimeException('Cannot write a part of the package ' . basename($this->path));
        }
        $this->stream['count']++;
    }

    /** Ends the list started by begin() and adds it to the package. */
    public function end(): void
    {
        if ($this->stream === null) {
            return;
        }
        ['handle' => $handle, 'temp' => $temp, 'file' => $file, 'count' => $count] = $this->stream;
        $this->stream = null;
        fwrite($handle, $count === 0 ? ']' : "\n]");
        fclose($handle);
        $this->zip->addFile($temp, $file);
        $this->added($file, $count);
    }

    /**
     * Drops the list being written, when its section failed: a file cut in
     * the middle is not valid JSON, and the index says the section failed.
     */
    public function abort(): void
    {
        if ($this->stream !== null) {
            fclose($this->stream['handle']);
            $this->stream = null;
        }
    }

    private function added(string $file, int $count): void
    {
        if ($this->current !== null) {
            $this->sections[$this->current]['files'][] = $file;
            $this->sections[$this->current]['count'] += $count;
        }
    }

    private static function encode(array $value): string
    {
        return (string)json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    /**
     * Adds a binary file of the user, read from disk when the package is
     * closed (ZipArchive keeps the path, not the bytes). Returns the path
     * inside the package, to be written in the JSON record.
     */
    public function file(string $source, string $name): ?string
    {
        if (!is_file($source) || !is_readable($source)) {
            return null;
        }
        $target = 'files/' . self::safeName($name);
        $this->zip->addFile($source, $target);
        if ($this->current !== null) {
            $this->sections[$this->current]['files'][] = $target;
        }

        return $target;
    }

    /**
     * Adds a binary file read from a stream, for the files that are not on
     * a local disk: copied next to the package, deleted when it is closed.
     *
     * @param resource $source
     */
    public function stream($source, string $name): ?string
    {
        $temp = tempnam(dirname($this->path), 'part-');
        if ($temp === false) {
            throw new RuntimeException('Cannot write a part of the package ' . basename($this->path));
        }
        $this->parts[] = $temp;
        $handle = fopen($temp, 'wb');
        $copied = $handle !== false && stream_copy_to_stream($source, $handle) !== false;
        if ($handle !== false) {
            fclose($handle);
        }
        if (is_resource($source)) {
            fclose($source);
        }

        return $copied ? $this->file($temp, $name) : null;
    }

    /** A note of the current section, shown in the index. */
    public function note(string $text): void
    {
        if ($this->current !== null) {
            $this->sections[$this->current]['note'] = $text;
        }
    }

    /** Marks the current section as failed, with the reason. */
    public function fail(string $text): void
    {
        if ($this->current !== null) {
            $this->sections[$this->current]['failed'] = true;
            $this->sections[$this->current]['note'] = $text;
        }
    }

    /**
     * Writes the index and closes the ZIP.
     *
     * @param array<string, string> $missing label => reason of the sections not exported
     */
    public function close(string $title, string $intro, array $missing): void
    {
        $this->end();
        try {
            $this->zip->addFromString('index.html', $this->index($title, $intro, $missing));
            if (!$this->zip->close()) {
                throw new RuntimeException('Cannot write the package ' . basename($this->path));
            }
        } finally {
            $this->removeParts();
        }
    }

    /** The part files never outlive the writer, whatever happened. */
    public function __destruct()
    {
        $this->abort();
        $this->removeParts();
    }

    private function removeParts(): void
    {
        foreach ($this->parts as $part) {
            if (is_file($part)) {
                @unlink($part);
            }
        }
        $this->parts = [];
    }

    /** The sections written, for the record of the export. */
    public function sections(): array
    {
        return $this->sections;
    }

    /**
     * A file name that cannot climb out of its folder of the package. A long
     * one is cut in the middle: the start holds the id that makes it unique,
     * the end the extension.
     */
    public static function safeName(string $name): string
    {
        $name = str_replace(['\\', "\0"], '/', $name);
        $parts = array_filter(explode('/', $name), static fn($p) => $p !== '' && $p !== '.' && $p !== '..');
        $name = implode('/', array_map(static fn($p) => preg_replace('/[^\p{L}\p{N}._ -]+/u', '_', $p), $parts));

        if (mb_strlen($name) > 180) {
            $name = mb_substr($name, 0, 140) . '_' . mb_substr($name, -39);
        }

        return $name === '' ? 'file' : $name;
    }

    private function index(string $title, string $intro, array $missing): string
    {
        $html = '<!DOCTYPE html><html lang="' . Html::encode(Yii::$app->language) . '"><head><meta charset="utf-8">'
            . '<title>' . Html::encode($title) . '</title>'
            . '<style>body{font-family:system-ui,sans-serif;max-width:52em;margin:2em auto;padding:0 1em;line-height:1.5;color:#222}'
            . 'h1{font-size:1.6em}h2{font-size:1.2em;margin-top:2em}code{background:#f3f3f3;padding:0 .3em}'
            . '.missing{color:#8a4b00}.failed{color:#a00}</style></head><body>';
        $html .= '<h1>' . Html::encode($title) . '</h1><p>' . Html::encode($intro) . '</p>';
        $html .= '<h2>' . Html::encode(Yii::t('GdprToolsModule.base', 'What this package contains')) . '</h2><ul>';
        foreach ($this->sections as $section) {
            $html .= '<li><strong>' . Html::encode($section['label']) . '</strong>';
            if ($section['failed']) {
                $html .= ' — <span class="failed">' . Html::encode(Yii::t('GdprToolsModule.base', 'could not be exported: {reason}', ['reason' => $section['note']])) . '</span>';
            } else {
                $html .= ' — ' . Html::encode(Yii::t('GdprToolsModule.base', '{count} records', ['count' => $section['count']]));
                $json = array_values(array_filter($section['files'], static fn($f) => str_starts_with($f, 'data/')));
                if ($json !== []) {
                    $html .= ' (' . implode(', ', array_map(static fn($f) => '<code>' . Html::encode($f) . '</code>', $json)) . ')';
                }
                if ($section['note'] !== '') {
                    $html .= '<br><small>' . Html::encode($section['note']) . '</small>';
                }
            }
            $html .= '</li>';
        }
        $html .= '</ul>';
        $html .= '<h2>' . Html::encode(Yii::t('GdprToolsModule.base', 'What this package does not contain')) . '</h2>';
        if ($missing === []) {
            $html .= '<p>' . Html::encode(Yii::t('GdprToolsModule.base', 'Every section known to this export is included. Modules installed on the platform that do not take part in the export may still hold data about you: ask the administrators.')) . '</p>';
        } else {
            $html .= '<ul class="missing">';
            foreach ($missing as $label => $reason) {
                $html .= '<li><strong>' . Html::encode($label) . '</strong> — ' . Html::encode($reason) . '</li>';
            }
            $html .= '</ul><p>' . Html::encode(Yii::t('GdprToolsModule.base', 'Modules installed on the platform that do not take part in the export may also hold data about you: ask the administrators.')) . '</p>';
        }
        $html .= '<h2>' . Html::encode(Yii::t('GdprToolsModule.base', 'How to read it')) . '</h2><p>'
            . Html::encode(Yii::t('GdprToolsModule.base', 'The folder "data" holds the same information as JSON files, readable by programs and by other services. The folder "files" holds the files you uploaded, as they are.'))
            . '</p></body></html>';

        return $html;
    }
}
