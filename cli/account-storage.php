#!/usr/bin/env php
<?php

// Explicit offline operator tool. Does not initialize the application or log
// identities. Ownership must come from the operator's authoritative records.
if ('cli' !== PHP_SAPI) {
	exit(1);
}
$options = getopt('', ['offline', 'storage:', 'map:', 'resume', 'reattest', 'dry-run', 'draft']);
if (!isset($options['offline'], $options['storage'], $options['map'])) {
	fwrite(STDERR, "Usage: php cli/account-storage.php --offline [--dry-run] [--resume] --storage=/absolute/private/storage --map=/private/authoritative.json\n"
		."       php cli/account-storage.php --offline --reattest [--resume] --storage=... --map=...\n"
		."       php cli/account-storage.php --offline --draft --storage=... --map=/private/new-file.json\n");
	exit(2);
}
if (isset($options['draft']) && array_intersect_key($options, ['dry-run' => 1, 'reattest' => 1, 'resume' => 1])) {
	fwrite(STDERR, "A draft cannot be combined with other operations.\n");
	exit(2);
}
if (isset($options['dry-run'], $options['reattest'])) {
	fwrite(STDERR, "Dry-run cannot be combined with re-attestation.\n");
	exit(2);
}
require dirname(__DIR__).'/snappymail/v/0.0.0/app/libraries/MailSo/Base/Utils.php';
require dirname(__DIR__).'/snappymail/v/0.0.0/app/libraries/snappymail/storage/accountpath.php';
try {
	$path = $options['map'];
	$isWindows = 'Windows' === PHP_OS_FAMILY;
	$privateMapStat = static function ($stat) use ($isWindows) : bool {
		return $stat && 0100000 === ($stat['mode'] & 0170000) && 1 === $stat['nlink']
			&& ($isWindows || !($stat['mode'] & 0077)) && $stat['size'] <= 8388608;
	};
	$absoluteStoragePath = $isWindows
		? 1 === preg_match('/^[A-Za-z]:[\\\\\/]/D', $options['storage'])
		: str_starts_with($options['storage'], '/');
	if (!$absoluteStoragePath) {
		throw new RuntimeException('--storage must be an absolute path');
	}
	if (isset($options['draft'])) {
		$json = json_encode((new \SnappyMail\Storage\AccountPath($options['storage'], false, true))->DraftMap(),
			JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		umask(0077);
		$handle = @fopen($path, 'xb');
		if (!$handle || strlen($json) !== fwrite($handle, $json) || !fclose($handle)) {
			throw new RuntimeException('The file for the draft exists already or can not be written');
		}
		fwrite(STDOUT, "Draft written. Compare every entry with your own records, then set authoritative_ownership to true.\n");
		exit(0);
	}
	$stat = @lstat($path);
	if (!$stat) {
		throw new RuntimeException('The map file does not exist');
	}
	if (!$privateMapStat($stat)) {
		throw new RuntimeException('The map must be an ordinary file of at most 8 MiB that only its owner can read (mode 0600)');
	}
	if ($isWindows) {
		\SnappyMail\Storage\AccountPath::CheckPrivateFile($path);
	}
	$handle = @fopen($path, 'rb');
	if (!$handle) {
		throw new RuntimeException('Invalid private ownership map');
	}
	try {
		$opened = fstat($handle);
		$current = @lstat($path);
		if (!$privateMapStat($opened) || !$privateMapStat($current)
			|| $stat['dev'] !== $opened['dev'] || $stat['ino'] !== $opened['ino']
			|| $opened['dev'] !== $current['dev'] || $opened['ino'] !== $current['ino']) {
			throw new RuntimeException('Invalid private ownership map');
		}
		$contents = stream_get_contents($handle, 8388609);
		$afterRead = fstat($handle);
		$current = @lstat($path);
		if (false === $contents || !$privateMapStat($afterRead) || !$privateMapStat($current)
			|| $afterRead['dev'] !== $opened['dev']
			|| $afterRead['ino'] !== $opened['ino'] || $afterRead['size'] !== strlen($contents)
			|| $current['dev'] !== $opened['dev'] || $current['ino'] !== $opened['ino']
			|| strlen($contents) > 8388608) {
			throw new RuntimeException('Invalid private ownership map');
		}
		if ($isWindows) {
			\SnappyMail\Storage\AccountPath::CheckPrivateFile($path);
		}
	} finally {
		fclose($handle);
	}
	$map = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
	$storage = new \SnappyMail\Storage\AccountPath($options['storage'], !isset($options['dry-run']));
	if (isset($options['dry-run'])) {
		$storage->PreviewAdoption($map, isset($options['resume']));
		fwrite(STDOUT, "Dry-run metadata preflight passed; adoption is not confirmed.\n");
		exit(0);
	} else if (isset($options['reattest'])) {
		$storage->Reattest($map, isset($options['resume']));
	} else {
		$storage->Adopt($map, isset($options['resume']));
	}
	fwrite(STDOUT, "Ownership registry published; no account data moved.\n");
} catch (Throwable $error) {
	// Neither text contains account names
	fwrite(STDERR, 'Reason: '.(\SnappyMail\Storage\AccountPath::$refusal
		?: ($error instanceof JsonException ? 'The map is not valid JSON' : $error->getMessage()))."\n");
	fwrite(STDERR, "Account storage unavailable; offline operator ownership review required. No automatic recovery.\n");
	exit(1);
}
