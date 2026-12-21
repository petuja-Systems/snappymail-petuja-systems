#!/usr/bin/env php
<?php

if ('cli' !== PHP_SAPI) {
	http_response_code(404);
	exit(1);
}

\ini_set('display_errors', '0');
\ini_set('log_errors', '0');
\error_reporting(0);
\ob_start();
\set_error_handler(static function (int $severity, string $message, string $file, int $line) : bool {
	if (!(\error_reporting() & $severity)) {
		return true;
	}
	throw new \ErrorException('Runtime warning', 0, $severity, $file, $line);
});

$emit = static function (array $result, int $status) : never {
	if (\ob_get_level()) {
		\ob_clean();
	}
	\fwrite(STDOUT, \json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
	exit($status);
};

$usage = "Usage: php cli/account-storage-migrate.php --offline --preflight --storage=/absolute/private/storage --map=/private/authoritative.json\n"
	."       php cli/account-storage-migrate.php --offline --manifest --side=source|target --storage=/absolute/private/storage --map=/private/authoritative.json --output=/private/manifest.json\n"
	."       php cli/account-storage-migrate.php --offline --verify-manifest --side=source|target --storage=/absolute/private/storage --map=/private/authoritative.json --input=/private/manifest.json\n"
	."       php cli/account-storage-migrate.php --offline --rollback --transaction=<32-lowercase-hex> --storage=/absolute/private/storage --map=/private/authoritative.json\n"
	."       php cli/account-storage-migrate.php --help\n"
	."M2.1 provides an advisory, read-only metadata preflight. M2.2 provides private manifests.\n"
	."       php cli/account-storage-migrate.php --offline --rollback --transaction=<32-lowercase-hex> --storage=/absolute/private/storage --map=/private/authoritative.json --m8-context=/root-protected/rollback-context.json\n"
	."M2.6 rollback requires a separately provisioned root-protected M8 context, compatible immutable release, and authenticated M9 service-admission adapter.\n";

$args = $argv;
\array_shift($args);
if (['--help'] === $args) {
	if (\ob_get_level()) {
		\ob_clean();
	}
	\fwrite(STDOUT, $usage);
	exit(0);
}

$seen = [];
$flags = [];
$options = [];
foreach ($args as $argument) {
	if (\in_array($argument, ['--offline', '--preflight', '--manifest', '--verify-manifest', '--rollback'], true)) {
		if (isset($seen[$argument])) {
			$emit(['status' => 'error', 'code' => 'invalid_arguments'], 2);
		}
		$seen[$argument] = true;
		$flags[$argument] = true;
		continue;
	}
	$key = null;
	$value = null;
	foreach (['storage', 'map', 'side', 'output', 'input', 'transaction', 'm8-context'] as $candidate) {
		$prefix = '--'.$candidate.'=';
		if (\str_starts_with($argument, $prefix)) {
			$key = $candidate;
			$value = \substr($argument, \strlen($prefix));
			break;
		}
	}
	if (null === $key) {
		$emit(['status' => 'error', 'code' => 'invalid_arguments'], 2);
	}
	$pathSegments = \explode('/', \str_replace('\\', '/', $value));
	if (isset($seen[$key]) || '' === $value || \str_contains($value, "\0") || \str_contains($value, '://')
		|| ('side' !== $key && (\in_array('.', $pathSegments, true) || \in_array('..', $pathSegments, true)))) {
		$emit(['status' => 'error', 'code' => 'invalid_arguments'], 2);
	}
	$seen[$key] = true;
	$options[$key] = $value;
}

$isRollback = isset($flags['--rollback']);
$modeCount = (int) isset($flags['--preflight']) + (int) isset($flags['--manifest'])
	+ (int) isset($flags['--verify-manifest']) + (int) $isRollback;
if (!isset($flags['--offline']) || 1 !== $modeCount || !isset($options['storage'], $options['map'])) {
	$emit(['status' => 'error', 'code' => 'invalid_arguments'], 2);
}

$isManifest = isset($flags['--manifest']);
$isPreflight = isset($flags['--preflight']);
$validFlags = $isRollback ? ['--offline', '--rollback']
	: ($isPreflight ? ['--offline', '--preflight']
		: ($isManifest ? ['--offline', '--manifest'] : ['--offline', '--verify-manifest']));
$validOptions = $isRollback ? ['storage', 'map', 'transaction', 'm8-context']
	: ($isPreflight ? ['storage', 'map']
		: ($isManifest ? ['storage', 'map', 'side', 'output'] : ['storage', 'map', 'side', 'input']));
if (\array_diff(\array_keys($flags), $validFlags) || \array_diff(\array_keys($options), $validOptions)
	|| \array_diff($validOptions, \array_keys($options))) {
	$emit(['status' => 'error', 'code' => 'invalid_arguments'], 2);
}
if ($isRollback && !\preg_match('/\A[a-f0-9]{32}\z/', $options['transaction'])) {
	$emit(['status' => 'error', 'code' => 'invalid_arguments'], 2);
}
$isAbsolute = static function (string $path) : bool {
	return 'Windows' === PHP_OS_FAMILY
		? 1 === \preg_match('/^[A-Za-z]:[\\\/]/D', $path)
		: \str_starts_with($path, '/');
};
$hasTrustedDirectoryChain = static function (string $path, int $expectedUid) use ($isAbsolute) : bool {
	if (!$isAbsolute($path) || $path !== (\realpath($path) ?: '')) {
		return false;
	}
	$directory = \dirname($path);
	while (true) {
		$directoryStat = @\lstat($directory);
		if (!\is_array($directoryStat) || 0040000 !== ($directoryStat['mode'] & 0170000)
			|| !\in_array($directoryStat['uid'], [0, $expectedUid], true)) {
			return false;
		}
		$directoryMode = $directoryStat['mode'] & 07777;
		if (($directoryMode & 0022) && !(0 === $directoryStat['uid'] && ($directoryMode & 01000))) {
			return false;
		}
		if ('/' === $directory) {
			return true;
		}
		$parent = \dirname($directory);
		if ($parent === $directory) {
			return false;
		}
		$directory = $parent;
	}
};
if (!$isAbsolute($options['storage']) || !$isAbsolute($options['map'])
	|| ($isRollback && !$isAbsolute($options['m8-context']))
	|| (!$isPreflight && !$isRollback && (!\in_array($options['side'], ['source', 'target'], true)
		|| !$isAbsolute($options[$isManifest ? 'output' : 'input'])))) {
	$emit(['status' => 'error', 'code' => 'invalid_arguments'], 2);
}

if ($isRollback) {
	if ('Linux' !== PHP_OS_FAMILY || 8 !== PHP_INT_SIZE || \version_compare(PHP_VERSION, '8.5.14', '<')) {
		$emit(['status' => 'unsupported', 'code' => 'unsupported_platform_or_runtime'], 3);
	}

	try {
		$contextPath = $options['m8-context'];
		$contextStat = @\lstat($contextPath);
		$expectedUid = \function_exists('posix_geteuid') ? \posix_geteuid() : 0;
		if (!$hasTrustedDirectoryChain($contextPath, $expectedUid)
			|| !\is_array($contextStat) || 0100000 !== ($contextStat['mode'] & 0170000)
			|| !\in_array($contextStat['mode'] & 0777, [0400, 0600], true)
			|| $contextStat['uid'] !== $expectedUid || 1 !== $contextStat['nlink']
			|| $contextPath !== (\realpath($contextPath) ?: '')) {
			$emit(['status' => 'error', 'code' => 'rollback_context_refused'], 1);
		}
		$contextBytes = false;
		if ($contextStat['size'] <= 65536) {
			$contextHandle = @\fopen($contextPath, 'rb');
			if (\is_resource($contextHandle)) {
				try {
					$contextBytes = @\stream_get_contents($contextHandle, 65537);
				} finally {
					@\fclose($contextHandle);
				}
			}
		}
		$contextAfter = @\lstat($contextPath);
		if (!\is_string($contextBytes) || \strlen($contextBytes) > 65536 || !\is_array($contextAfter)
			|| $contextStat['dev'] !== $contextAfter['dev'] || $contextStat['ino'] !== $contextAfter['ino']
			|| $contextStat['mode'] !== $contextAfter['mode'] || $contextStat['uid'] !== $contextAfter['uid']
			|| $contextStat['size'] !== $contextAfter['size'] || $contextStat['mtime'] !== $contextAfter['mtime']
			|| $contextStat['ctime'] !== $contextAfter['ctime']) {
			$emit(['status' => 'error', 'code' => 'rollback_context_refused'], 1);
		}
		$context = \json_decode($contextBytes, true, 32, JSON_THROW_ON_ERROR);
		if (!\is_array($context) || 'petuja.email/account-storage-m26-rollback-context' !== ($context['format'] ?? null)
			|| 1 !== ($context['version'] ?? null) || $context['storage_path'] !== $options['storage']
			|| $context['transaction_id'] !== $options['transaction']
			|| $context['ownership_map_path'] !== $options['map']) {
			$emit(['status' => 'error', 'code' => 'rollback_context_mismatch'], 1);
		}
		$helperPath = $context['m9_admission_helper_path'] ?? '';
		$gatePath = $context['m9_storage_gate_path'] ?? '';
		$m9ContextPath = $context['m9_context_path'] ?? '';
		foreach ([[$helperPath, $context['m9_admission_helper_sha256'] ?? null],
			[$gatePath, $context['m9_storage_gate_sha256'] ?? null]] as [$trustedPath, $expectedDigest]) {
			if (!\is_string($trustedPath) || !$isAbsolute($trustedPath)
				|| !$hasTrustedDirectoryChain($trustedPath, $expectedUid) || !\is_string($expectedDigest)
				|| !\preg_match('/\A[a-f0-9]{64}\z/', $expectedDigest)
				|| $trustedPath !== (\realpath($trustedPath) ?: '')) {
				$emit(['status' => 'error', 'code' => 'rollback_context_refused'], 1);
			}
			$fileStat = @\lstat($trustedPath);
			if (!\is_array($fileStat) || 0100000 !== ($fileStat['mode'] & 0170000)
				|| $fileStat['uid'] !== $expectedUid || 1 !== $fileStat['nlink']
				|| ($fileStat['mode'] & 0022) || !\is_string(@\hash_file('sha256', $trustedPath))
				|| !\hash_equals($expectedDigest, @\hash_file('sha256', $trustedPath))) {
				$emit(['status' => 'error', 'code' => 'rollback_context_refused'], 1);
			}
		}
		if (!\is_string($m9ContextPath) || !$isAbsolute($m9ContextPath)) {
			$emit(['status' => 'error', 'code' => 'rollback_context_refused'], 1);
		}
		$pythonPath = '/usr/bin/python3';
		if (!\is_executable($pythonPath)) {
			$emit(['status' => 'unsupported', 'code' => 'rollback_helper_unavailable'], 3);
		}
		$command = [$pythonPath, '-I', $helperPath, '--operation', 'rollback', '--storage', $options['storage'],
			'--context', $m9ContextPath, '--storage-gate', $gatePath, '--m8-context', $contextPath,
			'--transaction', $options['transaction'], '--map', $options['map']];
		$environment = ['PATH' => '/usr/sbin:/usr/bin:/sbin:/bin', 'LC_ALL' => 'C', 'LANG' => 'C',
			'PYTHONNOUSERSITE' => '1', 'PYTHONDONTWRITEBYTECODE' => '1', 'PETUJA_PHP_CLI' => PHP_BINARY];
		$descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
		$process = \proc_open($command, $descriptors, $pipes, null, $environment);
		if (!\is_resource($process)) {
			$emit(['status' => 'error', 'code' => 'rollback_helper_unavailable'], 1);
		}
		\fclose($pipes[0]);
		$output = \stream_get_contents($pipes[1]);
		\fclose($pipes[1]);
		$errorOutput = \stream_get_contents($pipes[2]);
		\fclose($pipes[2]);
		$helperStatus = \proc_close($process);
		try {
			$result = \json_decode($output, true, 16, JSON_THROW_ON_ERROR);
		} catch (\Throwable $error) {
			$result = null;
		}
		if (0 === $helperStatus && \is_array($result) && 'ok' === ($result['status'] ?? null)
			&& 'deployment_rollback_complete' === ($result['code'] ?? null)) {
			$emit($result, 0);
		}
		$failure = \is_string($errorOutput) ? \trim($errorOutput) : '';
		$failure = \preg_match('/\A[a-z0-9_]{1,96}\z/', $failure) ? $failure : 'rollback_refused';
		$emit(['status' => 'error', 'code' => $failure], 1);
	}
	catch (\Throwable $error) {
		$emit(['status' => 'error', 'code' => 'rollback_refused'], 1);
	}
}

try {
	require dirname(__DIR__).'/snappymail/v/0.0.0/app/libraries/snappymail/storage/accountpath.php';
	if (!\SnappyMail\Storage\AccountPath::MigrationPreflightSupported()) {
		$emit(['status' => 'unsupported', 'code' => 'unsupported_platform_or_runtime'], 3);
	}
	// This is the dedicated read-only construction path. The preflight performs
	// its own complete marker/registry comparison without entering runtime APIs.
	$storage = new \SnappyMail\Storage\AccountPath($options['storage'], false, true);
	if ($isPreflight) {
		$result = $storage->MigrationPreflightFile($options['map'], dirname(__DIR__));
		$result['status'] = 'ok';
		$result['code'] = 'advisory_metadata_preflight_passed';
		$emit($result, 0);
	}

	$plan = $storage->MigrationManifestPlan($options['map'], dirname(__DIR__));
	$payload = [
		'operation' => $isManifest ? 'create' : 'verify',
		'side' => $options['side'],
		'artifact_path' => $options[$isManifest ? 'output' : 'input'],
		'stores' => $plan['stores'],
		'roots' => $plan['roots'],
	];
	$helperPath = __DIR__.'/../snappymail/v/0.0.0/app/libraries/snappymail/storage/accountmanifest.py';
	$pythonPath = '/usr/bin/python3';
	if (!\is_executable($pythonPath)) {
		$emit(['status' => 'unsupported', 'code' => 'manifest_helper_unavailable'], 3);
	}
	$command = [$pythonPath, '-I', $helperPath];
	$descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
	$environment = [
		'PATH' => '/usr/bin:/bin',
		'LC_ALL' => 'C',
		'PYTHONNOUSERSITE' => '1',
		'PYTHONDONTWRITEBYTECODE' => '1',
	];
	$process = \proc_open($command, $descriptors, $pipes, null, $environment);
	if (!\is_resource($process)) {
		$emit(['status' => 'error', 'code' => 'manifest_refused'], 1);
	}
	$payloadBytes = \json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
	$written = 0;
	while ($written < \strlen($payloadBytes)) {
		$count = \fwrite($pipes[0], \substr($payloadBytes, $written));
		if (false === $count || 0 === $count) {
			\proc_terminate($process);
			$emit(['status' => 'error', 'code' => 'manifest_refused'], 1);
		}
		$written += $count;
	}
	\fclose($pipes[0]);
	$helperOutput = \stream_get_contents($pipes[1]);
	\fclose($pipes[1]);
	\stream_get_contents($pipes[2]);
	\fclose($pipes[2]);
	$helperStatus = \proc_close($process);
	try {
		$helperResult = \json_decode($helperOutput, true, 16, JSON_THROW_ON_ERROR);
	} catch (\Throwable $error) {
		$emit(['status' => 'error', 'code' => 'manifest_refused'], 1);
	}
	if (0 === $helperStatus && \is_array($helperResult) && 'ok' === ($helperResult['status'] ?? null)
		&& \in_array($helperResult['code'] ?? null, ['manifest_created', 'manifest_verified'], true)) {
		$planAfter = $storage->MigrationManifestPlan($options['map'], dirname(__DIR__));
		if ($planAfter !== $plan) {
			$emit(['status' => 'error', 'code' => 'manifest_refused'], 1);
		}
		$emit($helperResult, 0);
	}
	if (\is_array($helperResult) && 'error' === ($helperResult['status'] ?? null)
		&& \in_array($helperResult['code'] ?? null, ['manifest_refused', 'manifest_mismatch', 'unsupported_platform_or_runtime'], true)) {
		$emit($helperResult, 1);
	}
	$emit(['status' => 'error', 'code' => 'manifest_refused'], 1);
} catch (\Throwable $error) {
	$emit(['status' => 'error', 'code' => $isPreflight ? 'preflight_refused' : 'manifest_refused'], 1);
}
