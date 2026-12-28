<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Config;

use Flarum\ExtensionManager\Exception\RefusedException;
use Flarum\Locale\TranslatorInterface;

/**
 * Reading and writing the two files Composer will not let you get wrong twice.
 *
 * composer.json and auth.json are the files that decide whether Composer can
 * run at all. A malformed composer.json does not degrade a site, it stops every
 * future install and update dead — including the one that would put it back. So
 * every write here is: validate, back up, write to a temporary file, fsync, and
 * rename into place.
 *
 * The rename is what makes it safe. A half-written composer.json is
 * unrecoverable from the admin screen that wrote it; rename(2) is atomic, so a
 * reader sees either the old file or the new one and never a partial one.
 */
class JsonFile
{
    /**
     * Keys Composer's schema says are objects. Written as `{}` when empty
     * even if this file never had them, since a list there is not the same
     * thing: an empty `config` written as `[]` is a different file to Composer.
     */
    public const OBJECT_KEYS = [
        'require', 'require-dev', 'conflict', 'replace', 'provide', 'suggest',
        'autoload', 'autoload-dev', 'config', 'extra', 'scripts', 'scripts-descriptions',
        'scripts-aliases', 'support', 'archive', 'php-ext',
    ];

    /**
     * Where the file as read had a JSON object, as key paths.
     *
     * Decoded into PHP arrays, `{}` and `[]` are both an empty array, and
     * writing one back gave `[]`. Remembering which was which lets a
     * read-modify-write change only what it meant to.
     *
     * @var array<string,true>
     */
    protected array $objects = [];

    public function __construct(
        protected TranslatorInterface $translator,
        protected string $path,
    ) {
    }

    public function exists(): bool
    {
        return is_file($this->path);
    }

    /** @return array<string,mixed> */
    public function read(): array
    {
        if (! $this->exists()) {
            return [];
        }

        $raw = @file_get_contents($this->path);

        if ($raw === false) {
            throw new RefusedException($this->translator->trans('flarum-extension-manager.api.config.json_unreadable', ['path' => $this->path]), 'file_unreadable', 500);
        }

        $data = json_decode($raw, true);

        if (! is_array($data)) {
            /*
             * Refuse rather than treat it as empty. Returning [] here would
             * mean the next write replaces a file we could not understand with
             * one built from nothing — turning a file somebody could still fix
             * by hand into one whose contents are gone.
             */
            throw new RefusedException(
                $this->translator->trans('flarum-extension-manager.api.config.json_invalid', ['file' => basename($this->path), 'error' => json_last_error_msg() ?: $this->translator->trans('flarum-extension-manager.api.config.unknown_error')])
            );
        }

        $this->objects = [];
        $this->rememberObjects(json_decode($raw), '');

        return $data;
    }

    protected function rememberObjects(mixed $node, string $path): void
    {
        if ($node instanceof \stdClass) {
            $this->objects[$path] = true;
        }

        if (is_array($node) || $node instanceof \stdClass) {
            foreach ((array) $node as $key => $child) {
                $this->rememberObjects($child, $path."\0".$key);
            }
        }
    }

    /**
     * Take one entry out of a list in the data, keeping it a list.
     *
     * The objects are remembered by key path, and a list's index is part of
     * that path. Renumbering the list without moving what was remembered
     * left every later entry's `{}` recorded under the index it used to
     * have, so an empty `options` one entry down was written back as `[]`.
     *
     * @param array<string,mixed> $data
     * @param string $list the top-level key that holds the list
     * @return array<string,mixed>
     */
    public function withoutListEntry(array $data, string $list, int $index): array
    {
        if (! is_array($data[$list] ?? null)) {
            return $data;
        }

        unset($data[$list][$index]);
        $data[$list] = array_values($data[$list]);
        $prefix = "\0".$list;

        $objects = [];

        foreach (array_keys($this->objects) as $path) {
            if (! str_starts_with($path, $prefix."\0")) {
                $objects[$path] = true;

                continue;
            }

            $rest = substr($path, strlen($prefix) + 1);
            $at = strpos($rest, "\0");
            $i = (int) ($at === false ? $rest : substr($rest, 0, $at));

            if ($i === $index) {
                continue;
            }

            $objects[$i > $index ? $prefix."\0".($i - 1).($at === false ? '' : substr($rest, $at)) : $path] = true;
        }

        $this->objects = $objects;

        return $data;
    }

    /**
     * The data with every array that was an object when read, or that the
     * schema says is one, turned back into an object for encoding.
     */
    protected function withObjects(mixed $node, string $path): mixed
    {
        if (! is_array($node)) {
            return $node;
        }

        $out = [];

        foreach ($node as $key => $child) {
            $out[$key] = $this->withObjects($child, $path."\0".$key);
        }

        $known = isset($this->objects[$path])
            || $path === ''
            || (substr_count($path, "\0") === 1 && in_array(substr($path, 1), self::OBJECT_KEYS, true));

        return $known && array_is_list($out) ? (object) $out : $out;
    }

    /**
     * @param array<string,mixed> $data
     * @param int $mode the most open the file may be; 0600 for secrets. An
     *                  existing file keeps its own mode where that is tighter.
     * @param bool $backup false for a file that holds secrets: a copy of one
     *                     is one more place for them to leak from
     */
    public function write(array $data, int $mode = 0664, bool $backup = true): void
    {
        $json = json_encode($this->withObjects($data, ''), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($json === false) {
            throw new RefusedException($this->translator->trans('flarum-extension-manager.api.config.json_encode_failed', ['file' => basename($this->path), 'error' => json_last_error_msg()]), 'file_unwritable', 500);
        }

        // Prove it parses before it goes anywhere near the real path.
        if (json_decode($json, true) === null) {
            throw new RefusedException($this->translator->trans('flarum-extension-manager.api.config.json_refuse_write', ['file' => basename($this->path)]), 'file_unwritable', 500);
        }

        if ($this->exists()) {
            $mode &= fileperms($this->path) & 0777;
        }

        $tmp = $this->path.'.extension-manager-'.bin2hex(random_bytes(4));
        $handle = $this->create($tmp, $mode);

        if ($handle === false) {
            throw new RefusedException($this->translator->trans('flarum-extension-manager.api.config.json_write_failed', ['path' => $this->path]), 'file_unwritable', 500);
        }

        try {
            $written = @fwrite($handle, $json."\n");
            fflush($handle);
            // The file must be on disk before the rename, or a crash between the
            // two leaves an empty file where a valid one used to be.
            @fsync($handle);
        } finally {
            fclose($handle);
        }

        $copy = null;

        // A full disk truncates a write, and half a file must not replace a good one, or its backup.
        if ($written !== strlen($json) + 1 || ($backup && $this->exists() && ($copy = $this->copy($mode)) === null)) {
            @unlink($tmp);

            throw new RefusedException($this->translator->trans('flarum-extension-manager.api.fs.write_failed', ['path' => $this->path]), 'file_unwritable', 500);
        }

        if (! @rename($tmp, $this->path)) {
            @unlink($tmp);
            $copy === null || @unlink($copy);

            throw new RefusedException($this->translator->trans('flarum-extension-manager.api.config.json_replace_failed', ['path' => $this->path]), 'file_unwritable', 500);
        }

        $this->replaceBackup($copy);

        // What was written is what a further write from this instance edits.
        $this->objects = [];
        $this->rememberObjects(json_decode($json), '');
    }

    /**
     * A new file, created with $mode from the start.
     *
     * Not created and then chmodded: in between, a file made with the umask's
     * permissions (often world-readable) can be opened by another user, and an
     * open handle keeps reading whatever is written later, auth.json secrets
     * included. The umask is restored before anything else runs.
     *
     * @return resource|false
     */
    protected function create(string $path, int $mode)
    {
        $umask = umask(0777 & ~$mode);

        try {
            return @fopen($path, 'x');
        } finally {
            umask($umask);
        }
    }

    /** A copy of the file as it is, with its own permissions, or null when it could not be made whole. */
    protected function copy(int $mode): ?string
    {
        $contents = @file_get_contents($this->path);
        $copy = $this->path.'.extension-manager-backup.'.bin2hex(random_bytes(4));

        if ($contents === false || ($handle = $this->create($copy, $mode)) === false) {
            return null;
        }

        $written = @fwrite($handle, $contents);
        fclose($handle);

        if ($written !== strlen($contents)) {
            @unlink($copy);

            return null;
        }

        return $copy;
    }

    /**
     * Keep the previous contents, once, or none when there is no copy to keep.
     *
     * Beside the file rather than in a temp directory, so somebody debugging a
     * broken site at 2am finds it without being told where to look. One copy,
     * replaced by the next write, rather than one per write kept for ever.
     */
    protected function replaceBackup(?string $copy): void
    {
        $kept = $this->path.'.extension-manager-backup';

        if ($copy !== null && ! @rename($copy, $kept)) {
            $kept = $copy;
        }

        foreach (glob($this->path.'.extension-manager-backup*') ?: [] as $old) {
            if ($copy === null || $old !== $kept) {
                @unlink($old);
            }
        }
    }
}
