<?php

function fmZipAddPath($zip, $source, $base, $entry, &$count, &$bytes) {
    if (is_link($source) || !fmInsideBase($source, $base)) {
        return false;
    }

    if (is_dir($source)) {
        if (!$zip->addEmptyDir($entry)) return false;

        foreach (scandir($source) as $name) {
            if ($name === '.' || $name === '..') continue;

            if (!fmZipAddPath(
                $zip,
                $source . '/' . $name,
                $base,
                $entry . '/' . $name,
                $count,
                $bytes
            )) return false;
        }
        return true;
    }

    if (!is_file($source)) return false;

    $size = filesize($source);
    $count++;
    $bytes += $size;

    if ($count > 5000 || $bytes > 512 * 1024 * 1024) {
        return false;
    }

    return $zip->addFile($source, $entry);
}

function fmCreateZip($source, $target, $base) {
    if (file_exists($target) || is_link($target)) return false;

    $zip = new ZipArchive();
    if ($zip->open($target, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
        return false;
    }

    $count = 0;
    $bytes = 0;
    $ok = fmZipAddPath(
        $zip,
        $source,
        $base,
        basename($source),
        $count,
        $bytes
    );

    $closed = $zip->close();

    if (!$ok || !$closed) {
        @unlink($target);
        return false;
    }

    @chmod($target, 0644);
    return true;
}

function fmExtractZip($zipPath, $target, $base) {
    if (!is_file($zipPath) || is_link($zipPath)
        || !fmInsideBase($zipPath, $base)
        || file_exists($target) || is_link($target)) {
        return false;
    }

    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) return false;

    if ($zip->numFiles > 5000) {
        $zip->close();
        return false;
    }

    if (!@mkdir($target, 0755)) {
        $zip->close();
        return false;
    }

    $total = 0;
    $ok = true;

    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        $name = $stat['name'] ?? '';

        if ($name === '' || str_contains($name, "\0")
            || str_contains($name, '\\') || str_starts_with($name, '/')
            || preg_match('/^[A-Za-z]:/', $name)) {
            $ok = false;
            break;
        }

        $isDir = str_ends_with($name, '/');
        $parts = explode('/', rtrim($name, '/'));

        foreach ($parts as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                $ok = false;
                break 2;
            }
        }

        $opsys = 0;
        $attributes = 0;
        if ($zip->getExternalAttributesIndex($i, $opsys, $attributes)
            && $opsys === ZipArchive::OPSYS_UNIX) {
            $mode = ($attributes >> 16) & 0170000;
            if ($mode === 0120000) {
                $ok = false;
                break;
            }
        }

        $size = (int)($stat['size'] ?? 0);
        $total += $size;

        if ($total > 512 * 1024 * 1024) {
            $ok = false;
            break;
        }

        $destination = $target . '/' . implode('/', $parts);
        $parent = dirname($destination);

        if (!is_dir($parent)) {
            if (!@mkdir($parent, 0755, true)) {
                $ok = false;
                break;
            }
        }

        if ($isDir) {
            if (!is_dir($destination) && !@mkdir($destination, 0755)) {
                $ok = false;
                break;
            }
            continue;
        }

        if (file_exists($destination) || is_link($destination)) {
            $ok = false;
            break;
        }

        $input = $zip->getStream($name);
        $output = @fopen($destination, 'x');

        if (!$input || !$output) {
            if ($input) fclose($input);
            if ($output) fclose($output);
            $ok = false;
            break;
        }

        $written = stream_copy_to_stream($input, $output);
        fclose($input);
        fclose($output);

        if ($written === false || $written !== $size) {
            $ok = false;
            break;
        }

        @chmod($destination, 0644);
    }

    $zip->close();

    if (!$ok) {
        fmRemoveTree($target, $base);
        return false;
    }

    return true;
}

function fmCreateMultiZip($names, $sourceDir, $target, $base) {
    if (file_exists($target) || is_link($target)) return false;

    $zip = new ZipArchive();
    if ($zip->open($target, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
        return false;
    }

    $count = 0;
    $bytes = 0;
    $ok = true;

    foreach ($names as $name) {
        if (!fmValidName($name)) {
            $ok = false;
            break;
        }

        $source = $sourceDir . '/' . $name;

        if (!file_exists($source) || is_link($source)
            || !fmInsideBase($source, $base)) {
            $ok = false;
            break;
        }

        if (!fmZipAddPath($zip, $source, $base, $name, $count, $bytes)) {
            $ok = false;
            break;
        }
    }

    $closed = $zip->close();

    if (!$ok || !$closed) {
        @unlink($target);
        return false;
    }

    @chmod($target, 0644);
    return true;
}
