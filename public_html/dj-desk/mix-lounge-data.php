<?php
declare(strict_types=1);

function loadMix(string $storage, string $id): array {
    $path = $storage . '/' . $id . '.json';
    if (is_file($path)) {
        $mix = json_decode(file_get_contents($path) ?: '', true);
        if (!is_array($mix)) {
            mixFail(503, 'Saved mix data is unavailable.');
        }
        return $mix;
    }
    $mix = ['title' => '', 'description' => '', 'audio' => null, 'cover' => null, 'enabled' => false, 'tracks' => []];
    if ($id !== 'dance-mix-1') {
        return $mix;
    }
    $mix['title'] = 'Dance Mix 1.0';
    $mix['description'] = 'Dance / Club';
    $tracks = [
        ['David Guetta, Becky Hill & Ella Henderson', 'Crazy What Love Can Do'],
        ['Tiësto & Tate McRae', '10:35'],
        ['Becky Hill & David Guetta', 'Remember'],
        ['John Summit & Hayla', 'Where You Are'],
        ['Calvin Harris ft. Ayah Marar', 'Thinking About You'],
        ['RÜFÜS DU SOL', 'Innerbloom'],
        ['Tiësto & Charli XCX', 'Hot In It'],
        ['Morgan Wallen', 'Smile'],
        ['Chappell Roan', 'Pink Pony Club'],
        ['Tiësto', 'Drifting'],
        ['Kim Petras & Nicki Minaj', 'Alone'],
        ['Krewella', 'Enjoy the Ride'],
        ['Tritonal ft. Phoebe Ryan', 'Now or Never'],
        ['Amelia Lily', 'Party Over'],
    ];
    foreach ($tracks as [$artist, $title]) {
        $mix['tracks'][] = ['artist' => $artist, 'title' => $title, 'start' => null];
    }
    return $mix;
}

function mixLibrary(string $storage): array {
    $ids = ['dance-mix-1'];
    foreach (glob($storage . '/*.json') ?: [] as $file) {
        $id = basename($file, '.json');
        if ($id !== 'dance-mix-1' && preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', $id)) {
            $ids[] = $id;
        }
    }
    return $ids;
}

function publicMixLibrary(string $storage): array {
    $public = [];
    foreach (mixLibrary($storage) as $id) {
        $mix = loadMix($storage, $id);
        if (!empty($mix['enabled']) && !empty($mix['audio']) && is_file($storage . '/' . $mix['audio'])) {
            $public[$id] = $mix['title'];
        }
    }
    return $public;
}

function mixText($value, int $limit, bool $required = false): string {
    if (!is_string($value) || !preg_match('//u', $value)) {
        throw new InvalidArgumentException('Enter valid text.');
    }
    $value = trim($value);
    if (($required && $value === '') || strlen($value) > $limit * 4) {
        throw new InvalidArgumentException('Check the title, artist or description length.');
    }
    return $value;
}

function saveMix(string $storage, string $id): void {
    if (empty($_POST) && empty($_FILES)) {
        mixFail(413, 'Save request is empty or exceeds the server upload limit.');
    }

    $created = [];
    $obsolete = [];
    $lockPath = $storage . '/' . $id . '.lock';
    $lock = is_link($lockPath) ? false : @fopen($lockPath, 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        mixFail(503, 'The mix could not be locked for editing.');
    }
    $error = null;
    try {
        $mix = loadMix($storage, $id);
        if (($mix['revision'] ?? '') !== ($_POST['revision'] ?? '')) {
            $error = [409, 'This mix changed in another window. Reload before saving again.'];
            return;
        }
        $mix['title'] = mixText($_POST['title'] ?? null, 160, true);
        $mix['description'] = mixText($_POST['description'] ?? '', 2000);
        $tracks = json_decode(is_string($_POST['tracks'] ?? null) ? $_POST['tracks'] : '', true);
        if (!is_array($tracks) || count($tracks) > 200 || array_values($tracks) !== $tracks) {
            throw new InvalidArgumentException('Enter a valid list of up to 200 tracks.');
        }
        $last = -1;
        $mix['tracks'] = [];
        foreach ($tracks as $track) {
            $start = $track['start'] ?? null;
            if ($start !== null) {
                if ((!is_float($start) && !is_int($start)) || !is_finite((float)$start) || $start < 0 || $start <= $last) {
                    throw new InvalidArgumentException('Transition times must be nonnegative and increase in track order.');
                }
                $last = $start;
            }
            $mix['tracks'][] = [
                'artist' => mixText($track['artist'] ?? null, 200, true),
                'title' => mixText($track['title'] ?? null, 200, true),
                'start' => $start,
            ];
        }

        $mix['enabled'] = ($_POST['enabled'] ?? '') === '1';
        foreach (['audio', 'cover'] as $kind) {
            $upload = $_FILES[$kind] ?? null;
            if ($upload === null || $upload['error'] === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $max = $kind === 'audio' ? 128 * 1024 * 1024 : 5 * 1024 * 1024;
            if ($upload['error'] !== UPLOAD_ERR_OK || $upload['size'] > $max || !is_uploaded_file($upload['tmp_name'])) {
                throw new InvalidArgumentException($kind === 'audio'
                    ? 'MP3 upload failed. Check the server upload limit (128 MiB maximum).'
                    : 'Artwork upload failed. Use an image up to 5 MiB.');
            }
            $type = (new finfo(FILEINFO_MIME_TYPE))->file($upload['tmp_name']);
            $extensions = $kind === 'audio'
                ? ['audio/mpeg' => 'mp3']
                : ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
            if (!isset($extensions[$type])) {
                throw new InvalidArgumentException($kind === 'audio' ? 'Choose an MP3 recording.' : 'Choose JPEG, PNG or WebP artwork.');
            }
            $name = bin2hex(random_bytes(16)) . '.' . $extensions[$type];
            $path = $storage . '/' . $name;
            if (!move_uploaded_file($upload['tmp_name'], $path)) {
                throw new RuntimeException('Upload could not be stored.');
            }
            $created[] = $path;
            if (DIRECTORY_SEPARATOR === '/' && !chmod($path, 0600)) {
                throw new RuntimeException('Upload permissions could not be secured.');
            }
            $old = $kind === 'audio' ? $mix['audio'] : ($mix['cover']['name'] ?? null);
            if ($old !== null) {
                $obsolete[] = $storage . '/' . $old;
            }
            $mix[$kind] = $kind === 'audio' ? $name : ['name' => $name, 'type' => $type];
        }
        if ($mix['enabled'] && empty($mix['audio'])) {
            throw new InvalidArgumentException('Upload a recording before enabling the mix.');
        }
        $mix['revision'] = bin2hex(random_bytes(12));
        $temp = $storage . '/' . $mix['revision'] . '.tmp';
        $created[] = $temp;
        $json = json_encode($mix, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (file_put_contents($temp, $json) !== strlen($json) || !rename($temp, $storage . '/' . $id . '.json')) {
            throw new RuntimeException('Mix could not be saved.');
        }
        $created = [];
        foreach ($obsolete as $path) {
            @unlink($path);
        }
    } catch (InvalidArgumentException $exception) {
        $error = [422, $exception->getMessage()];
    } catch (Throwable $exception) {
        $error = [503, 'The mix could not be saved. Try again.'];
    } finally {
        foreach ($created as $path) {
            @unlink($path);
        }
        flock($lock, LOCK_UN);
        fclose($lock);
        if ($error !== null) {
            mixFail(...$error);
        }
    }
}

function sendMixFile(string $path, string $type, string $method): void {
    $file = is_link($path) ? false : @fopen($path, 'rb');
    if ($file === false) {
        mixFail(404, 'Media is unavailable.');
    }
    $size = fstat($file)['size'];
    $first = 0;
    $last = $size - 1;
    $range = $_SERVER['HTTP_RANGE'] ?? '';
    if ($range !== '') {
        $valid = preg_match('/^bytes=(\d*)-(\d*)$/D', $range, $parts);
        if ($valid && $parts[1] !== '') {
            $first = (int)$parts[1];
            $last = $parts[2] === '' ? $last : min($last, (int)$parts[2]);
        } elseif ($valid && $parts[2] !== '' && (int)$parts[2] > 0) {
            $first = max(0, $size - (int)$parts[2]);
        } else {
            $valid = false;
        }
        if (!$valid || $first > $last) {
            header('Content-Range: bytes */' . $size);
            mixFail(416, 'Requested range is unavailable.');
        }
        http_response_code(206);
        header("Content-Range: bytes $first-$last/$size");
    }
    header('Accept-Ranges: bytes');
    header('Content-Type: ' . $type);
    header('Content-Length: ' . ($last - $first + 1));
    if ($method !== 'HEAD') {
        fseek($file, $first);
        $remaining = $last - $first + 1;
        while ($remaining > 0 && !feof($file) && !connection_aborted()) {
            $bytes = fread($file, min(262144, $remaining));
            if ($bytes === false || $bytes === '') {
                break;
            }
            echo $bytes;
            $remaining -= strlen($bytes);
        }
    }
    fclose($file);
    exit;
}
