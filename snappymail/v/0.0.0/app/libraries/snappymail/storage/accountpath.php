<?php

namespace SnappyMail\Storage;

/**
 * Account identity, not a lossy filename, owns storage. Legacy bindings require
 * an offline operator attestation; authentication is never ownership evidence.
 * The private registry and directory skeletons survive account-data deletion.
 */
final class AccountPath
{
	private string $base;
	private string $requestedBase;
	private string $namespace = '';
	private string $authorityPath;
	private string $storageBinding;
	private ?array $acceptanceAuthority = null;
	private ?array $acceptanceAuthorityStat = null;
	private ?array $preflightRegistryStat = null;
	private int $preflightObjects = 0;
	private bool $preflightOnly = false;
	private bool $nativeOnly = false;
	private ?string $localDemoRoot = null;
	private static array $gates = [];
	private static array $windowsAclVerified = [];
	private static array $windowsAclAbsentVerified = [];
	private const MAIN_DIRS = ['.sessions', '.sign_me', '.pgp', '.gnupg', '.smime', '.files'];
	private const MAX_REGISTRY_BYTES = 8388608;
	private const MAX_MAP_ENTRIES = 50000;
	private const MAX_SUPPORTED_RUNTIME_BINDINGS = 512;
	private const MAX_PREFLIGHT_ENTRIES = 100000;
	private const MAX_PREFLIGHT_DEPTH = 64;
	private const MAX_JSON_DEPTH = 16;
	private const MAX_AUTHORITY_BYTES = 4096;

	private string $inspected = '';
	/** Why the last object was refused, for the offline tool */
	public static string $refusal = '';

	public function __construct(string $base, bool $createParent = true, bool $preflightOnly = false)
	{
		if (\defined('PETUJA_NATIVE_STORAGE_ONLY') && !\is_bool(\constant('PETUJA_NATIVE_STORAGE_ONLY'))) {
			$this->fail();
		}
		$this->nativeOnly = \defined('PETUJA_NATIVE_STORAGE_ONLY') && \constant('PETUJA_NATIVE_STORAGE_ONLY');
		if ($preflightOnly && $createParent) {
			$this->fail();
		}
		$this->preflightOnly = $preflightOnly;
		$base = \rtrim($base, '/\\');
		$this->requestedBase = $base;
		$this->localDemoRoot = $this->detectLocalDemoRoot($base);
		$windowsBaseKey = \strtolower(\str_replace('/', '\\', $base));
		if ('Windows' === PHP_OS_FAMILY && !$this->localDemoRoot && !isset(self::$windowsAclVerified[$windowsBaseKey])) {
			$verified = $this->runWindowsAclHelper('VerifyStorageBasePath', $base);
			if (!\in_array($verified, ['OK', 'MISSING'], true)) {
				$this->fail();
			}
			if ('OK' === $verified) {
				self::$windowsAclVerified[$windowsBaseKey] = true;
			}
		}
		$parent = \realpath(\dirname($base));
		if (false === $parent && $createParent) {
			\MailSo\Base\Utils::mkdir(\dirname($base));
			if ('Windows' === PHP_OS_FAMILY && !$this->localDemoRoot) {
				$verified = $this->runWindowsAclHelper('VerifyStorageBasePath', $base);
				if (!\in_array($verified, ['OK', 'MISSING'], true)) {
					$this->fail();
				}
				if ('OK' === $verified) {
					self::$windowsAclVerified[$windowsBaseKey] = true;
				}
			}
			$parent = \realpath(\dirname($base));
		}
		if (false === $parent || !\is_dir($parent)) {
			$this->fail();
		}
		$this->base = $parent.'/'.\basename($base);
		$this->namespace = $this->base.'-v2';
		$this->authorityPath = $parent.'/.account-storage-m9-acceptance.json';
		$this->storageBinding = self::StorageBinding($this->base);
		if (!$this->preflightOnly) {
			// Also reject a pre-acceptance M9 candidate without its independent marker.
			// This check is read-only and must run before any later gate or allocation.
			$this->assertRuntimeAuthority();
		}
	}

	private function fail(string $reason = '') : void
	{
		$caller = \debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2);
		if ('cli' === PHP_SAPI) {
			$object = $this->namespace && \str_starts_with($this->inspected, $this->namespace)
				? \preg_replace('#[^/]*@[^/]*#', '(address)', \substr($this->inspected, \strlen($this->namespace) + 1)) ?: '.'
				: 'an object outside of the account directories';
			self::$refusal = ($reason ?: 'Refused by '.($caller[1]['function'] ?? '').'() in line '.($caller[0]['line'] ?? 0))
				.'. Last inspected: '.\addcslashes($object, "\0..\37\177..\377");
		} else {
			// Every account is refused, so the operator needs to know which object is meant.
			// The owner directories are digests; names with an address are not written to the log.
			$object = $this->namespace && \str_starts_with($this->inspected, $this->namespace)
				? \preg_replace(['/([a-f0-9]{8})[a-f0-9]{56}/', '#[^/]*@[^/]*#'], ['$1...', '(address)'], \substr($this->inspected, \strlen(\dirname($this->namespace)) + 1))
				: 'an object outside of storage-v2';
			\error_log('petuja.email: account storage refused by '.($caller[1]['function'] ?? '').'() in line '
				.($caller[0]['line'] ?? 0).', last inspected: '.\addcslashes($object, "\0..\37\177..\377"));
		}
		throw new \RuntimeException('Account storage unavailable; operator ownership review required');
	}

	public static function Identity(string $main, string $child = '') : string
	{
		foreach ([$main, $child] as $value) {
			if ('' !== $value && (\strlen($value) > 1024 || !\preg_match('//u', $value)
				|| \preg_match('/[\x00-\x1f\x7f]/', $value) || false === \strpos($value, '@')
				|| '@' === $value[0] || '@' === \substr($value, -1))) {
				throw new \InvalidArgumentException('Invalid account storage identity');
			}
		}
		if ('' === $main) {
			throw new \InvalidArgumentException('Invalid account storage identity');
		}
		return \hash('sha256', "petuja.email/account-storage/v2\0".\pack('N', \strlen($main)).$main
			.\pack('N', \strlen($child)).$child);
	}

	/** A canonical path binding; this is not an account identity or ownership proof. */
	public static function StorageBinding(string $base) : string
	{
		return \hash('sha256', "petuja.email/account-storage-m9/storage-binding/v1\0".$base);
	}

	private static function decodeJsonStrict(string $json, int $maxBytes) : mixed
	{
		if (\strlen($json) > $maxBytes || \str_starts_with($json, "\xEF\xBB\xBF")) {
			throw new \InvalidArgumentException('Invalid private metadata');
		}
		$length = \strlen($json);
		$position = 0;
		$skipWhitespace = static function () use (&$position, $length, $json) : void {
			while ($position < $length && \str_contains(" \t\r\n", $json[$position])) {
				++$position;
			}
		};
		$readString = static function () use (&$position, $length, $json) : string {
			$start = $position;
			if ($position >= $length || '"' !== $json[$position]) {
				throw new \InvalidArgumentException('Invalid private metadata');
			}
			++$position;
			while ($position < $length) {
				$character = $json[$position++];
				if ('\\' === $character) {
					if ($position >= $length) {
						throw new \InvalidArgumentException('Invalid private metadata');
					}
					++$position;
				} else if ('"' === $character) {
					$token = \substr($json, $start, $position - $start);
					$key = \json_decode($token, false, 2, JSON_THROW_ON_ERROR);
					if (!\is_string($key)) {
						throw new \InvalidArgumentException('Invalid private metadata');
					}
					return $key;
				}
			}
			throw new \InvalidArgumentException('Invalid private metadata');
		};
		$parseValue = null;
		$parseValue = static function (int $depth) use (&$parseValue, &$position, $length, $json, $skipWhitespace, $readString) : void {
			if ($depth > self::MAX_JSON_DEPTH) {
				throw new \InvalidArgumentException('Invalid private metadata');
			}
			$skipWhitespace();
			if ($position >= $length) {
				throw new \InvalidArgumentException('Invalid private metadata');
			}
			if ('{' === $json[$position]) {
				++$position;
				$skipWhitespace();
				if ($position < $length && '}' === $json[$position]) {
					++$position;
					return;
				}
				$keys = [];
				while (true) {
					$key = $readString();
					$keyId = "\0".$key;
					if (isset($keys[$keyId])) {
						throw new \InvalidArgumentException('Invalid private metadata');
					}
					$keys[$keyId] = true;
					$skipWhitespace();
					if ($position >= $length || ':' !== $json[$position++]) {
						throw new \InvalidArgumentException('Invalid private metadata');
					}
					$parseValue($depth + 1);
					$skipWhitespace();
					if ($position >= $length) {
						throw new \InvalidArgumentException('Invalid private metadata');
					}
					if ('}' === $json[$position]) {
						++$position;
						return;
					}
					if (',' !== $json[$position++]) {
						throw new \InvalidArgumentException('Invalid private metadata');
					}
					$skipWhitespace();
				}
			}
			if ('[' === $json[$position]) {
				++$position;
				$skipWhitespace();
				if ($position < $length && ']' === $json[$position]) {
					++$position;
					return;
				}
				while (true) {
					$parseValue($depth + 1);
					$skipWhitespace();
					if ($position >= $length) {
						throw new \InvalidArgumentException('Invalid private metadata');
					}
					if (']' === $json[$position]) {
						++$position;
						return;
					}
					if (',' !== $json[$position++]) {
						throw new \InvalidArgumentException('Invalid private metadata');
					}
				}
			}
			if ('"' === $json[$position]) {
				$readString();
				return;
			}
			while ($position < $length && !\str_contains(" \t\r\n,]}", $json[$position])) {
				++$position;
			}
			if ($position === 0) {
				throw new \InvalidArgumentException('Invalid private metadata');
			}
		};
		$parseValue(1);
		$skipWhitespace();
		if ($position !== $length) {
			throw new \InvalidArgumentException('Invalid private metadata');
		}
		// Break the recursive closure reference before allocating the decoded
		// registry. The strict pass may have used a 50,000-key duplicate table;
		// keeping its parser closures alive needlessly raises the decode peak.
		$parseValue = null;
		unset($parseValue, $readString, $skipWhitespace);
		return \json_decode($json, false, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
	}

	private static function objectFields(mixed $value) : array
	{
		if (!$value instanceof \stdClass) {
			throw new \InvalidArgumentException('Invalid private metadata');
		}
		return \get_object_vars($value);
	}

	/** Historical v2 writers JSON-encoded empty owner and child maps as []; accept only that empty legacy form. */
	private static function isRegistryMap(mixed $value) : bool
	{
		return $value instanceof \stdClass || [] === $value;
	}

	/** Enforce the snapshot's shared owner + child record ceiling on every read and write. */
	private static function assertBindingLimit(array $owners) : void
	{
		$count = \count($owners);
		if ($count > self::MAX_MAP_ENTRIES) {
			throw new \InvalidArgumentException('Invalid private metadata');
		}
		foreach ($owners as $owner) {
			if (!\is_array($owner) || !\is_array($owner['children'] ?? null)) {
				throw new \InvalidArgumentException('Invalid private metadata');
			}
			$count += \count($owner['children']);
			if ($count > self::MAX_MAP_ENTRIES) {
				throw new \InvalidArgumentException('Invalid private metadata');
			}
		}
	}

	/** M9 accepted runtime state has a measured lower ceiling than the v2 format. */
	private static function assertRuntimeBindingLimit(array $owners) : void
	{
		self::assertBindingLimit($owners);
		$count = \count($owners);
		if ($count > self::MAX_SUPPORTED_RUNTIME_BINDINGS) {
			throw new \InvalidArgumentException('Invalid private metadata');
		}
		foreach ($owners as $owner) {
			$count += \count($owner['children']);
			if ($count > self::MAX_SUPPORTED_RUNTIME_BINDINGS) {
				throw new \InvalidArgumentException('Invalid private metadata');
			}
		}
	}

	/** Count strict-decoded objects before materializing a second array registry. */
	private static function assertRuntimeObjectBindingLimit(mixed $owners) : void
	{
		$count = 0;
		if ($owners instanceof \stdClass) {
			foreach ($owners as $owner) {
				if (++$count > self::MAX_SUPPORTED_RUNTIME_BINDINGS || !($owner instanceof \stdClass)
					|| !\property_exists($owner, 'children')) {
					throw new \InvalidArgumentException('Invalid private metadata');
				}
				$children = $owner->children;
				if ($children instanceof \stdClass) {
					foreach ($children as $_child) {
						if (++$count > self::MAX_SUPPORTED_RUNTIME_BINDINGS) {
							throw new \InvalidArgumentException('Invalid private metadata');
						}
					}
				} elseif ([] !== $children) {
					throw new \InvalidArgumentException('Invalid private metadata');
				}
			}
		} elseif ([] !== $owners) {
			throw new \InvalidArgumentException('Invalid private metadata');
		}
	}

	private static function requireFields(\stdClass $value, array $required, array $optional = []) : array
	{
		$fields = \get_object_vars($value);
		$names = \array_keys($fields);
		\sort($names, SORT_STRING);
		$expected = \array_values(\array_unique(\array_merge($required, $optional)));
		\sort($expected, SORT_STRING);
		foreach ($required as $name) {
			if (!\property_exists($value, $name)) {
				throw new \InvalidArgumentException('Invalid private metadata');
			}
		}
		foreach ($names as $name) {
			if (!\in_array($name, $expected, true)) {
				throw new \InvalidArgumentException('Invalid private metadata');
			}
		}
		return $fields;
	}

	private static function sameFileStat(array $left, array $right) : bool
	{
		foreach (['dev', 'ino', 'mode', 'nlink', 'uid', 'gid', 'size', 'mtime', 'ctime'] as $field) {
			if (($left[$field] ?? null) !== ($right[$field] ?? null)) {
				return false;
			}
		}
		return true;
	}

	private function assertProtectedAncestry(string $path) : void
	{
		if ('Windows' === PHP_OS_FAMILY) {
			return;
		}
		if (!\str_starts_with($path, '/') || \str_contains($path, "\0")) {
			$this->fail();
		}
		$current = '/';
		$root = @\lstat($current);
		if (!$root || 0040000 !== ($root['mode'] & 0170000)) {
			$this->fail();
		}
		$parts = \array_values(\array_filter(\explode('/', $path), static fn ($part) => '' !== $part));
		foreach ($parts as $part) {
			if ('.' === $part || '..' === $part || '' === $part || \str_contains($part, '/')) {
				$this->fail();
			}
			$current = rtrim($current, '/').'/'.$part;
			\clearstatcache(true, $current);
			$stat = @\lstat($current);
			if (!$stat || 0040000 !== ($stat['mode'] & 0170000)
				|| (($stat['mode'] & 0022) && !($stat['mode'] & 01000))) {
				$this->fail();
			}
		}
		$canonical = @\realpath($path);
		if (false === $canonical || $canonical !== $path) {
			$this->fail();
		}
	}

	private function readPrivateControlFile(string $path, int $maxBytes) : array
	{
		$parentPath = \dirname($path);
		$parentStat = $this->directory($parentPath);
		if (!$this->privatePermissions($parentPath, $parentStat)) {
			$this->fail();
		}
		$before = $this->stat($path);
		if (0100000 !== ($before['mode'] & 0170000) || 1 !== $before['nlink']
			|| $before['size'] > $maxBytes || !$this->privatePermissions($path, $before)) {
			$this->fail();
		}
		if ('Windows' === PHP_OS_FAMILY && 'OK' !== $this->runWindowsAclHelper('VerifyPrivateFile', $path)) {
			$this->fail();
		}
		$handle = @\fopen($path, 'rb');
		if (!$handle) {
			$this->fail();
		}
		try {
			$opened = \fstat($handle);
			$current = @\lstat($path);
			if (!$opened || !$current || !self::sameFileStat($before, $opened)
				|| !self::sameFileStat($opened, $current)) {
				$this->fail();
			}
			$contents = \stream_get_contents($handle, $maxBytes + 1);
			$afterRead = \fstat($handle);
			$current = @\lstat($path);
			if (false === $contents || !$afterRead || !$current || \strlen($contents) > $maxBytes
				|| !self::sameFileStat($opened, $afterRead) || !self::sameFileStat($afterRead, $current)
				|| \strlen($contents) !== $afterRead['size']) {
				$this->fail();
			}
			return [$contents, $afterRead];
		} finally {
			\fclose($handle);
		}
	}

	private function readAcceptanceAuthority() : ?array
	{
		$this->acceptanceAuthorityStat = null;
		\clearstatcache(true, $this->authorityPath);
		$stat = @\lstat($this->authorityPath);
		if (false === $stat) {
			if (@\is_link($this->authorityPath)) {
				$this->fail();
			}
			if ('Windows' === PHP_OS_FAMILY
				&& 'MISSING' !== $this->runWindowsAclHelper('VerifyStoragePathOrMissing', $this->authorityPath)) {
				$this->fail();
			}
			$this->directory(\dirname($this->authorityPath));
			return null;
		}
		$this->assertProtectedAncestry(\dirname($this->authorityPath));
		$parent = $this->directory(\dirname($this->authorityPath));
		if (!$this->privatePermissions(\dirname($this->authorityPath), $parent)) {
			$this->fail();
		}
		[$contents, $authorityStat] = $this->readPrivateControlFile($this->authorityPath, self::MAX_AUTHORITY_BYTES);
		if (!self::sameFileStat($stat, $authorityStat)) {
			$this->fail();
		}
		$this->acceptanceAuthorityStat = $authorityStat;
		try {
			$authority = self::decodeJsonStrict($contents, self::MAX_AUTHORITY_BYTES);
			$fields = self::requireFields($authority, ['format', 'version', 'storage_binding', 'storage_instance', 'generation', 'acceptance_snapshot']);
			$snapshotFields = self::requireFields($authority->acceptance_snapshot, ['algorithm', 'version', 'digest']);
		} catch (\Throwable $error) {
			$this->fail();
		}
		if ('petuja.email/account-storage-m9-acceptance' !== $fields['format'] || 1 !== $fields['version']
			|| !\is_string($fields['storage_binding']) || !\preg_match('/^[a-f0-9]{64}$/D', $fields['storage_binding'])
			|| $fields['storage_binding'] !== $this->storageBinding
			|| !\is_string($fields['storage_instance']) || !\preg_match('/^[a-f0-9]{32}$/D', $fields['storage_instance'])
			|| !\is_string($fields['generation']) || !\preg_match('/^[a-f0-9]{32}$/D', $fields['generation'])
			|| 'sha-256' !== $snapshotFields['algorithm'] || 1 !== $snapshotFields['version']
			|| !\is_string($snapshotFields['digest']) || !\preg_match('/^[a-f0-9]{64}$/D', $snapshotFields['digest'])) {
			$this->fail();
		}
		return [
			'storage_binding' => $fields['storage_binding'],
			'storage_instance' => $fields['storage_instance'],
			'generation' => $fields['generation'],
			'acceptance_snapshot' => [
				'algorithm' => $snapshotFields['algorithm'],
				'version' => $snapshotFields['version'],
				'digest' => $snapshotFields['digest'],
			],
		];
	}

	private function assertRuntimeAuthority(?array $writeState = null, bool $synchronize = true) : void
	{
		if (null !== $writeState) {
			$writeKeys = self::sortedKeys($writeState);
			if (!\in_array($writeKeys, [['owners', 'version'], ['m9', 'owners', 'version']], true)
				|| 2 !== ($writeState['version'] ?? null) || !\is_array($writeState['owners'] ?? null)) {
				$this->fail();
			}
		}
		$authority = $this->readAcceptanceAuthority();
		if (null !== $authority) {
			$baseStat = $this->existingDirectoryStat($this->base);
			$namespaceStat = $this->existingDirectoryStat($this->namespace);
			if (null === $baseStat || null === $namespaceStat || $baseStat['dev'] !== $namespaceStat['dev']
				|| !$this->privatePermissions($this->base, $baseStat)
				|| !$this->privatePermissions($this->namespace, $namespaceStat)) {
				$this->fail();
			}
		}
		$registryPath = $this->namespace.'/.identity.json';
		\clearstatcache(true, $registryPath);
		$stat = @\lstat($registryPath);
		if (false === $stat) {
			if (@\is_link($registryPath) || null !== $authority) {
				$this->fail();
			}
			if (null !== $writeState && \array_key_exists('m9', $writeState)) {
				$this->fail();
			}
			$this->acceptanceAuthority = null;
			return;
		}
		$namespaceStat = $this->directory($this->namespace);
		if (!$this->privatePermissions($this->namespace, $namespaceStat)) {
			$this->fail();
		}
		// Native allocation replaces the registry atomically. A preflight outside the
		// writer gate must take a fresh snapshot under the same lock, without creating
		// or chmod'ing anything before authority has been established.
		if ($this->nativeOnly && $synchronize && !isset(self::$gates[$this->namespace])
			&& !$this->preflightOnly && null === $writeState) {
			$path = $this->namespace.'/.identity.lock';
			$before = $this->stat($path);
			if (0100000 !== ($before['mode'] & 0170000) || !$this->privatePermissions($path, $before)) {
				$this->fail();
			}
			$lock = @\fopen($path, 'rb');
			if (!$lock) {
				$this->fail();
			}
			try {
				if (!@\flock($lock, LOCK_SH)) {
					$this->fail();
				}
				$opened = \fstat($lock);
				$current = $this->stat($path);
				// Writers chmod the lock before flock, which can advance ctime.
				if (!$opened || $before['dev'] !== $opened['dev'] || $before['ino'] !== $opened['ino']
					|| $opened['dev'] !== $current['dev'] || $opened['ino'] !== $current['ino']
					|| !$this->privatePermissions($path, $current)) {
					$this->fail();
				}
				$this->assertRuntimeAuthority(null, false);
			} finally {
				\fclose($lock);
			}
			return;
		}
		[$contents, $registryReadStat] = $this->readPrivateControlFile($registryPath, self::MAX_REGISTRY_BYTES);
		if (!self::sameFileStat($stat, $registryReadStat)) {
			$this->fail();
		}
		try {
			$state = self::decodeJsonStrict($contents, self::MAX_REGISTRY_BYTES);
			$stateFields = self::requireFields($state, ['version', 'owners'], ['m9']);
			if (2 !== $stateFields['version'] || !self::isRegistryMap($stateFields['owners'])) {
				$this->fail();
			}
			$registryM9 = \array_key_exists('m9', $stateFields) ? $this->validateM9Metadata($state->m9) : null;
			if (null !== $authority) {
				self::assertRuntimeObjectBindingLimit($stateFields['owners']);
			}
			unset($state, $stateFields);
		} catch (\Throwable $error) {
			$this->fail();
		}
		if ((null === $authority) !== (null === $registryM9)) {
			$this->fail();
		}
		if (null !== $authority && $authority !== $registryM9) {
			$this->fail();
		}
		if (null !== $authority) {
			// Accepted state must be sound before a public writer creates the lock
			// file or changes its permissions. read() repeats these checks under the
			// lock and may then perform existing allocation/deletion recovery.
			if (\file_exists($this->namespace.'/.pending') || \is_link($this->namespace.'/.pending')) {
				$this->fail();
			}
			try {
				$runtimeState = \json_decode($contents, true, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
				unset($contents);
				if (!\is_array($runtimeState['owners'] ?? null)) {
					$this->fail();
				}
				self::assertRuntimeBindingLimit($runtimeState['owners']);
				$this->assertNativeAcceptedOwners($runtimeState['owners']);
				foreach ($runtimeState['owners'] as $ownerId => $owner) {
					if (!\is_string($ownerId) || !\is_array($owner)
						|| !\is_string($owner['identity'] ?? null) || self::Identity($owner['identity']) !== $ownerId
						|| !\is_array($owner['children'] ?? null)) {
						$this->fail();
					}
					foreach ($owner['children'] as $childId => $child) {
						if (!\is_string($childId) || !\is_array($child)
							|| !\is_string($child['identity'] ?? null)
							|| self::Identity($owner['identity'], $child['identity']) !== $childId) {
							$this->fail();
						}
					}
					$this->validateOwner($owner, true);
				}
			} catch (\Throwable $error) {
				$this->fail();
			}
		}
		if (null !== $writeState) {
			if (\array_key_exists('m9', $writeState)) {
				if (!\is_array($writeState['m9'])) {
					$this->fail();
				}
				$writeM9 = $this->validateM9Metadata((object) $writeState['m9']);
				if (null === $authority || $writeM9 !== $authority) {
					$this->fail();
				}
				try {
					self::assertRuntimeBindingLimit($writeState['owners']);
				} catch (\Throwable $error) {
					$this->fail();
				}
				$this->assertNativeAcceptedOwners($writeState['owners']);
			} else if (null !== $authority) {
				$this->fail();
			}
		}
		$this->acceptanceAuthority = $authority;
	}

	/** An accepted M9 registry contains only native owner and child bindings. */
	private function assertNativeAcceptedOwners(array $owners) : void
	{
		foreach ($owners as $owner) {
			if (!\is_array($owner) || \array_key_exists('legacy', $owner)
				|| !\is_array($owner['children'] ?? null)) {
				$this->fail();
			}
			foreach ($owner['children'] as $child) {
				if (!\is_array($child) || \array_key_exists('legacy', $child)) {
					$this->fail();
				}
			}
		}
	}

	private function validateM9Metadata(mixed $metadata) : array
	{
		try {
			$fields = $metadata instanceof \stdClass
				? self::requireFields($metadata, ['schema_version', 'storage_binding', 'storage_instance', 'generation', 'acceptance_snapshot'])
				: (\is_array($metadata) ? $metadata : throw new \InvalidArgumentException('Invalid private metadata'));
			$snapshot = $fields['acceptance_snapshot'] ?? null;
			if ($snapshot instanceof \stdClass) {
				$snapshotFields = self::requireFields($snapshot, ['algorithm', 'version', 'digest']);
			} else if (\is_array($snapshot)) {
				$snapshotFields = $snapshot;
			} else {
				throw new \InvalidArgumentException('Invalid private metadata');
			}
		} catch (\Throwable $error) {
			$this->fail();
		}
		$expectedFields = ['schema_version', 'storage_binding', 'storage_instance', 'generation', 'acceptance_snapshot'];
		$actualFields = \array_keys($fields);
		\sort($actualFields, SORT_STRING);
		\sort($expectedFields, SORT_STRING);
		$expectedSnapshot = ['algorithm', 'version', 'digest'];
		$actualSnapshot = \array_keys($snapshotFields);
		\sort($actualSnapshot, SORT_STRING);
		\sort($expectedSnapshot, SORT_STRING);
		if ($actualFields !== $expectedFields || $actualSnapshot !== $expectedSnapshot
			|| 1 !== ($fields['schema_version'] ?? null)
			|| !\is_string($fields['storage_binding'] ?? null) || !\preg_match('/^[a-f0-9]{64}$/D', $fields['storage_binding'])
			|| $fields['storage_binding'] !== $this->storageBinding
			|| !\is_string($fields['storage_instance'] ?? null) || !\preg_match('/^[a-f0-9]{32}$/D', $fields['storage_instance'])
			|| !\is_string($fields['generation'] ?? null) || !\preg_match('/^[a-f0-9]{32}$/D', $fields['generation'])
			|| 'sha-256' !== ($snapshotFields['algorithm'] ?? null) || 1 !== ($snapshotFields['version'] ?? null)
			|| !\is_string($snapshotFields['digest'] ?? null) || !\preg_match('/^[a-f0-9]{64}$/D', $snapshotFields['digest'])) {
			$this->fail();
		}
		return [
			'storage_binding' => $fields['storage_binding'],
			'storage_instance' => $fields['storage_instance'],
			'generation' => $fields['generation'],
			'acceptance_snapshot' => [
				'algorithm' => $snapshotFields['algorithm'],
				'version' => $snapshotFields['version'],
				'digest' => $snapshotFields['digest'],
			],
		];
	}

	/** Canonical historical M9 acceptance digest; never recompute it for runtime use. */
	public static function AcceptanceSnapshotDigest(array $registry) : string
	{
		if (2 !== ($registry['version'] ?? null) || !\is_array($registry['owners'] ?? null)
			|| !\is_array($registry['m9'] ?? null)) {
			throw new \InvalidArgumentException('Invalid M9 snapshot input');
		}
		if (['m9', 'owners', 'version'] !== self::sortedKeys($registry)) {
			throw new \InvalidArgumentException('Invalid M9 snapshot input');
		}
		$m9 = $registry['m9'];
		$requiredM9 = ['schema_version', 'storage_binding', 'storage_instance', 'generation', 'acceptance_snapshot'];
		$actualM9 = \array_keys($m9);
		\sort($requiredM9, SORT_STRING);
		\sort($actualM9, SORT_STRING);
		$snapshot = $m9['acceptance_snapshot'] ?? null;
		$requiredSnapshot = ['algorithm', 'version', 'digest'];
		$actualSnapshot = \is_array($snapshot) ? \array_keys($snapshot) : [];
		\sort($requiredSnapshot, SORT_STRING);
		\sort($actualSnapshot, SORT_STRING);
		if ($actualM9 !== $requiredM9 || $actualSnapshot !== $requiredSnapshot
			|| 1 !== ($m9['schema_version'] ?? null)
			|| !\is_string($m9['storage_binding'] ?? null) || !\preg_match('/^[a-f0-9]{64}$/D', $m9['storage_binding'])
			|| !\is_string($m9['storage_instance'] ?? null) || !\preg_match('/^[a-f0-9]{32}$/D', $m9['storage_instance'])
			|| !\is_string($m9['generation'] ?? null) || !\preg_match('/^[a-f0-9]{32}$/D', $m9['generation'])
			|| 'sha-256' !== ($snapshot['algorithm'] ?? null) || 1 !== ($snapshot['version'] ?? null)
			|| !\is_string($snapshot['digest'] ?? null) || !\preg_match('/^[a-f0-9]{64}$/D', $snapshot['digest'])) {
			throw new \InvalidArgumentException('Invalid M9 snapshot input');
		}

		$owners = $registry['owners'];
		$ownerKeys = \array_keys($owners);
		\sort($ownerKeys, SORT_STRING);
		$records = [];
		$physical = [];
		foreach ($ownerKeys as $ownerId) {
			$owner = $owners[$ownerId];
			if (!\is_string($ownerId) || !\preg_match('/^[a-f0-9]{64}$/D', $ownerId)
				|| !\is_array($owner) || isset($owner['legacy'])
				|| ['children', 'dev', 'identity', 'ino'] !== self::sortedKeys($owner)
				|| !\is_string($owner['identity']) || self::Identity($owner['identity']) !== $ownerId
				|| !\is_int($owner['dev']) || $owner['dev'] < 0 || !\is_int($owner['ino']) || $owner['ino'] < 0
				|| !\is_array($owner['children'])) {
				throw new \InvalidArgumentException('Invalid M9 snapshot input');
			}
			$physicalKey = $owner['dev'].':'.$owner['ino'];
			if (isset($physical[$physicalKey])) {
				throw new \InvalidArgumentException('Invalid M9 snapshot input');
			}
			$physical[$physicalKey] = true;
			$records[] = ['M', '', $ownerId, $owner['identity'], $owner['dev'], $owner['ino']];
			$childKeys = \array_keys($owner['children']);
			\sort($childKeys, SORT_STRING);
			foreach ($childKeys as $childId) {
				$child = $owner['children'][$childId];
				if (!\is_string($childId) || !\preg_match('/^[a-f0-9]{64}$/D', $childId)
					|| !\is_array($child) || isset($child['legacy'])
					|| ['dev', 'identity', 'ino'] !== self::sortedKeys($child)
					|| !\is_string($child['identity']) || self::Identity($owner['identity'], $child['identity']) !== $childId
					|| !\is_int($child['dev']) || $child['dev'] < 0 || !\is_int($child['ino']) || $child['ino'] < 0) {
					throw new \InvalidArgumentException('Invalid M9 snapshot input');
				}
				$physicalKey = $child['dev'].':'.$child['ino'];
				if (isset($physical[$physicalKey])) {
					throw new \InvalidArgumentException('Invalid M9 snapshot input');
				}
				$physical[$physicalKey] = true;
				$records[] = ['C', $ownerId, $childId, $child['identity'], $child['dev'], $child['ino']];
			}
		}
		if (\count($records) > self::MAX_MAP_ENTRIES) {
			throw new \InvalidArgumentException('Invalid M9 snapshot input');
		}

		$hash = \hash_init('sha256');
		\hash_update($hash, "petuja.email/account-storage-m9/acceptance-snapshot/v1\0");
		\hash_update($hash, \pack('N', 2).\pack('N', 1).\pack('N', \count($records)));
		foreach ([$m9['storage_binding'], $m9['storage_instance'], $m9['generation']] as $field) {
			\hash_update($hash, \pack('N', \strlen($field)));
			\hash_update($hash, $field);
		}
		foreach ($records as [$type, $parentId, $recordId, $identity, $dev, $ino]) {
			\hash_update($hash, $type);
			foreach ([$parentId, $recordId, $identity, (string) $dev, (string) $ino] as $field) {
				\hash_update($hash, \pack('N', \strlen($field)));
				\hash_update($hash, $field);
			}
		}
		return \hash_final($hash);
	}

	private static function sortedKeys(array $value) : array
	{
		$keys = \array_keys($value);
		\sort($keys, SORT_STRING);
		return $keys;
	}

	private static function lengthPrefixed(string $value) : string
	{
		return \pack('N', \strlen($value)).$value;
	}

	public static function MigrationPreflightSupported() : bool
	{
		return 'Linux' === PHP_OS_FAMILY && 8 === PHP_INT_SIZE
			&& \version_compare(PHP_VERSION, '8.5.14', '>=');
	}

	/** Read-only M2.1 structural preflight. It deliberately does not acquire a lock. */
	public function MigrationPreflightFile(string $mapPath, string $sourceRoot) : array
	{
		if (!$this->preflightOnly || 'cli' !== PHP_SAPI || !self::MigrationPreflightSupported()
			|| !self::isSafeAbsoluteLocalPath($this->requestedBase) || $this->requestedBase !== $this->base
			|| !self::isSafeAbsoluteLocalPath($mapPath) || !self::isSafeAbsoluteLocalPath($sourceRoot)) {
			$this->fail();
		}
		$sourceRoot = \realpath($sourceRoot) ?: '';
		$canonicalMap = \realpath($mapPath) ?: '';
		if ('' === $sourceRoot || '' === $canonicalMap || $canonicalMap !== $mapPath
			|| self::pathIsWithin($canonicalMap, $sourceRoot)
			|| self::pathIsWithin($canonicalMap, $this->base)
			|| self::pathIsWithin($canonicalMap, $this->namespace)
			|| $canonicalMap === $this->authorityPath) {
			$this->fail();
		}
		$mapParent = $this->directory(\dirname($canonicalMap));
		$this->assertProtectedAncestry(\dirname($canonicalMap));
		$this->assertProtectedAncestry(\dirname($this->base));
		if (!$this->privatePermissions(\dirname($canonicalMap), $mapParent)) {
			$this->fail();
		}
		[$mapBytes, $mapStat] = $this->readPrivateControlFile($canonicalMap, self::MAX_REGISTRY_BYTES);
		try {
			$mapObject = self::decodeJsonStrict($mapBytes, self::MAX_REGISTRY_BYTES);
			$map = $this->validateMigrationMap($mapObject);
		} catch (\Throwable $error) {
			$this->fail();
		}

		$this->preflightObjects = 0;
		$baseStat = $this->existingDirectoryStat($this->base);
		$namespaceStat = $this->existingDirectoryStat($this->namespace);
		if (null === $baseStat && null !== $namespaceStat) {
			$this->fail();
		}
		if (null !== $baseStat && !$this->privatePermissions($this->base, $baseStat)) {
			$this->fail();
		}
		if (null !== $baseStat) {
			$this->assertProtectedAncestry($this->base);
		}
		if (null !== $namespaceStat && (!$this->privatePermissions($this->namespace, $namespaceStat)
			|| (null !== $baseStat && $namespaceStat['dev'] !== $baseStat['dev']))) {
			$this->fail();
		}
		if (null !== $namespaceStat) {
			$this->assertProtectedAncestry($this->namespace);
		}

		$registry = $this->readRegistryForPreflight($namespaceStat);
		$authority = $this->readAcceptanceAuthority();
		$authorityStat = $this->acceptanceAuthorityStat;
		if (null !== $authority && (null === $registry || !isset($registry['m9'])
			|| $authority !== $registry['m9'])) {
			$this->fail();
		}
		if (null !== $authority) {
			$this->assertNativeAcceptedOwners($registry['owners']);
		}
		$legacyRoots = $this->scanLegacyRoots($baseStat);
		$this->reconcileMigrationMap($map, $registry, $legacyRoots, $namespaceStat);
		$mapAfter = $this->existingRegularFileStat($canonicalMap);
		if (null === $mapAfter || !self::sameFileStat($mapStat, $mapAfter)) {
			$this->fail();
		}
		if (null !== $baseStat) {
			$baseAfter = $this->existingDirectoryStat($this->base);
			if (null === $baseAfter || !self::sameFileStat($baseStat, $baseAfter)) {
				$this->fail();
			}
		}
		if (null !== $namespaceStat) {
			$namespaceAfter = $this->existingDirectoryStat($this->namespace);
			if (null === $namespaceAfter || !self::sameFileStat($namespaceStat, $namespaceAfter)) {
				$this->fail();
			}
		}
		$registryPath = $this->namespace.'/.identity.json';
		$registryAfter = $this->existingRegularFileStat($registryPath);
		if (null === $this->preflightRegistryStat ? null !== $registryAfter
			: (null === $registryAfter || !self::sameFileStat($this->preflightRegistryStat, $registryAfter))) {
			$this->fail();
		}
		$authorityAfter = $this->readAcceptanceAuthority();
		if ($authority !== $authorityAfter
			|| (null === $authorityStat ? null !== $this->acceptanceAuthorityStat
				: (null === $this->acceptanceAuthorityStat || !self::sameFileStat($authorityStat, $this->acceptanceAuthorityStat)))) {
			$this->fail();
		}

		return [
			'accounts' => \count($map),
			'children' => \array_sum(\array_map(static fn ($owner) => \count($owner['children']), $map)),
			'legacy_roots' => \count($legacyRoots),
			'native_roots' => null === $registry ? 0 : \count(\array_filter($registry['owners'], static fn ($owner) => !isset($owner['legacy']))),
			'registry' => null === $registry ? 'absent' : 'present',
			'authority' => null === $authority ? 'absent' : 'matched',
		];
	}

	/**
	 * Return the validated logical-root map for the separate M2.2 manifest tool.
	 * This path reuses the M2.1 preflight and never opens account-file bodies.
	 */
	public function MigrationManifestPlan(string $mapPath, string $sourceRoot) : array
	{
		if (!$this->preflightOnly || 'cli' !== PHP_SAPI || !self::MigrationPreflightSupported()) {
			$this->fail();
		}
		[$mapBytesBefore, $mapStatBefore] = $this->readPrivateControlFile($mapPath, self::MAX_REGISTRY_BYTES);
		try {
			$map = $this->validateMigrationMap(self::decodeJsonStrict($mapBytesBefore, self::MAX_REGISTRY_BYTES));
		} catch (\Throwable $error) {
			$this->fail();
		}
		$summary = $this->MigrationPreflightFile($mapPath, $sourceRoot);
		[$mapBytesAfter, $mapStatAfter] = $this->readPrivateControlFile($mapPath, self::MAX_REGISTRY_BYTES);
		if ($mapBytesBefore !== $mapBytesAfter || !self::sameFileStat($mapStatBefore, $mapStatAfter)) {
			$this->fail();
		}

		$pendingRoots = [];
		foreach ($map as $ownerId => $owner) {
			$ownerSourcePath = 'legacy' === $owner['layout']
				? \explode('/', $owner['source']) : [$ownerId];
			$ownerSourceStore = 'legacy' === $owner['layout'] ? 'legacy' : 'native';
			$ownerKey = 'owner:'.$ownerId;
			$pendingRoots[] = [
				'_key' => $ownerKey,
				'_parent_key' => null,
				'kind' => 'main',
				'source_store' => $ownerSourceStore,
				'_source_path' => $ownerSourcePath,
				'target_store' => 'native',
				'_target_path' => [$ownerId],
			];
			foreach ($owner['children'] as $childId => $child) {
				$childSourcePath = $ownerSourcePath;
				if ('legacy' === $child['layout']) {
					$childSourcePath[] = $child['source'];
				} else {
					$childSourcePath[] = '.accounts-v2';
					$childSourcePath[] = $childId;
				}
				$pendingRoots[] = [
					'_key' => 'child:'.$ownerId.':'.$childId,
					'_parent_key' => $ownerKey,
					'kind' => 'child',
					'source_store' => $ownerSourceStore,
					'_source_path' => $childSourcePath,
					'target_store' => 'native',
					'_target_path' => [$ownerId, '.accounts-v2', $childId],
				];
			}
		}

		$sortKey = static function (array $root) : string {
			$key = $root['source_store']."\0";
			foreach ($root['_source_path'] as $part) {
				$key .= \pack('N', \strlen($part)).$part;
			}
			$key .= "\0".$root['target_store']."\0";
			foreach ($root['_target_path'] as $part) {
				$key .= \pack('N', \strlen($part)).$part;
			}
			return $key;
		};
	\usort($pendingRoots, static fn ($left, $right) => \strcmp($sortKey($left), $sortKey($right)));
		$rootIds = [];
		foreach ($pendingRoots as $index => $root) {
			$rootIds[$root['_key']] = \sprintf('r%08d', $index + 1);
		}
		$roots = [];
		foreach ($pendingRoots as $root) {
			$roots[] = [
				'id' => $rootIds[$root['_key']],
				'kind' => $root['kind'],
				'parent' => null === $root['_parent_key'] ? null : $rootIds[$root['_parent_key']],
				'source_store' => $root['source_store'],
				'source_path' => \array_map('bin2hex', $root['_source_path']),
				'target_store' => $root['target_store'],
				'target_path' => \array_map('bin2hex', $root['_target_path']),
			];
		}

		return [
			'summary' => $summary,
			'stores' => ['legacy' => $this->base, 'native' => $this->namespace],
			'roots' => $roots,
		];
	}

	private static function isSafeAbsoluteLocalPath(string $path) : bool
	{
		if ('' === $path || !\str_starts_with($path, '/') || \str_contains($path, "\0")
			|| \str_contains($path, '://') || \preg_match('/(^|\/)\.{1,2}(\/|$)/', $path)) {
			return false;
		}
		return true;
	}

	private static function pathIsWithin(string $path, string $parent) : bool
	{
		$parent = \rtrim($parent, '/');
		return $path === $parent || \str_starts_with($path, $parent.'/');
	}

	private function validateMigrationMap(mixed $mapObject) : array
	{
		$fields = self::requireFields($mapObject, ['format', 'version', 'authoritative_ownership', 'accounts']);
		if ('petuja.email/account-storage-map' !== $fields['format'] || 1 !== $fields['version']
			|| true !== $fields['authoritative_ownership'] || !\is_array($fields['accounts'])
			|| !\array_is_list($fields['accounts']) || \count($fields['accounts']) > self::MAX_MAP_ENTRIES) {
			$this->fail();
		}
		$accounts = [];
		$seenIdentities = $seenLegacyPaths = [];
		$entryCount = 0;
		foreach ($fields['accounts'] as $entryObject) {
			$entry = self::requireFields($entryObject, ['identity', 'layout', 'source', 'children']);
			if (!\is_string($entry['identity']) || !\is_string($entry['layout']) || !\is_string($entry['source'])
				|| !\is_array($entry['children']) || !\array_is_list($entry['children'])) {
				$this->fail();
			}
			$id = self::Identity($entry['identity']);
			if (isset($accounts[$id]) || isset($seenIdentities[$id])
				|| !\in_array($entry['layout'], ['legacy', 'v2'], true)) {
				$this->fail();
			}
			$this->validateMapSource($entry['layout'], $entry['source'], $entry['identity'], '');
			$children = [];
			$childNames = [];
			foreach ($entry['children'] as $childObject) {
				$childEntry = self::requireFields($childObject, ['identity', 'layout', 'source']);
				if (!\is_string($childEntry['identity']) || !\is_string($childEntry['layout'])
					|| !\is_string($childEntry['source']) || '' === $childEntry['identity']
					|| !\in_array($childEntry['layout'], ['legacy', 'v2'], true)) {
					$this->fail();
				}
				$childId = self::Identity($entry['identity'], $childEntry['identity']);
				if (isset($children[$childId])) {
					$this->fail();
				}
				$this->validateMapSource($childEntry['layout'], $childEntry['source'], $entry['identity'], $childEntry['identity']);
				if ('legacy' === $childEntry['layout']) {
					if (isset($childNames[$childEntry['source']])) {
						$this->fail();
					}
					$childNames[$childEntry['source']] = true;
				}
				$children[$childId] = [
					'identity' => $childEntry['identity'],
					'layout' => $childEntry['layout'],
					'source' => $childEntry['source'],
				];
				++$entryCount;
			}
			if ('legacy' === $entry['layout']) {
				if (isset($seenLegacyPaths[$entry['source']])) {
					$this->fail();
				}
				$seenLegacyPaths[$entry['source']] = true;
				foreach ($children as $child) {
					if ('legacy' === $child['layout']) {
						$legacyChildPath = $entry['source'].'/'.$child['source'];
						if (isset($seenLegacyPaths[$legacyChildPath])) {
							$this->fail();
						}
						$seenLegacyPaths[$legacyChildPath] = true;
					}
				}
			}
			$accounts[$id] = [
				'identity' => $entry['identity'],
				'layout' => $entry['layout'],
				'source' => $entry['source'],
				'children' => $children,
			];
			$seenIdentities[$id] = true;
			++$entryCount;
			if ($entryCount > self::MAX_MAP_ENTRIES) {
				$this->fail();
			}
		}
		return $accounts;
	}

	private function validateMapSource(string $layout, string $source, string $main, string $child) : void
	{
		if ('v2' === $layout) {
			$id = self::Identity($main, $child);
			if ($source !== $id || !\preg_match('/^[a-f0-9]{64}$/D', $source)) {
				$this->fail();
			}
			return;
		}
		$parts = \explode('/', $source);
		$expected = '' === $child ? 2 : 1;
		if (\count($parts) !== $expected || \strlen($source) > 1024) {
			$this->fail();
		}
		foreach ($parts as $part) {
			if ('' === $part || '.' === $part || '..' === $part || \strlen($part) > 255
				|| !\preg_match('//u', $part) || \preg_match('/[\\\\\x00-\x1f\x7f]/', $part)) {
				$this->fail();
			}
		}
		if ('' !== $child) {
			if ('.' === $source[0] || \in_array($source, \array_merge(self::MAIN_DIRS,
				['.accounts-v2', '.pending', '.identity.json', '.identity.lock', 'sign_me']), true)) {
				$this->fail();
			}
		} else if ('.' === $parts[0][0] || '.' === $parts[1][0]
			|| \in_array($parts[1], ['sign_me', '.accounts-v2', '.pending', '.identity.json', '.identity.lock'], true)) {
			$this->fail();
		}
	}

	private function existingDirectoryStat(string $path) : ?array
	{
		\clearstatcache(true, $path);
		$stat = @\lstat($path);
		if (false === $stat) {
			if (@\is_link($path)) {
				$this->fail();
			}
			return null;
		}
		$stat = $this->directory($path);
		return $stat;
	}

	private function readRegistryForPreflight(?array $namespaceStat) : ?array
	{
		$this->preflightRegistryStat = null;
		if (null === $namespaceStat) {
			return null;
		}
		$names = $this->preflightNames($this->namespace);
		foreach ($names as $name) {
			if ('.pending' === $name || \preg_match('/^\.identity-[a-f0-9]{24}$/D', $name)) {
				$this->fail();
			}
			if (!\in_array($name, ['.identity.json', '.identity.lock'], true)
				&& !\preg_match('/^[a-f0-9]{64}$/D', $name)) {
				$this->fail();
			}
		}
		$lockPath = $this->namespace.'/.identity.lock';
		$lockStat = $this->existingRegularFileStat($lockPath);
		if (null !== $lockStat && (0 !== $lockStat['size'] || !$this->privatePermissions($lockPath, $lockStat))) {
			$this->fail();
		}
		$registryPath = $this->namespace.'/.identity.json';
		$registryStat = $this->existingRegularFileStat($registryPath);
		if (null === $registryStat) {
			return null;
		}
		if ($registryStat['size'] > self::MAX_REGISTRY_BYTES || !$this->privatePermissions($registryPath, $registryStat)) {
			$this->fail();
		}
		[$json, $this->preflightRegistryStat] = $this->readPrivateControlFile($registryPath, self::MAX_REGISTRY_BYTES);
		if (!self::sameFileStat($registryStat, $this->preflightRegistryStat)) {
			$this->fail();
		}
		try {
			$registryObject = self::decodeJsonStrict($json, self::MAX_REGISTRY_BYTES);
			$registryFields = self::requireFields($registryObject, ['version', 'owners'], ['m9']);
			if (2 !== $registryFields['version'] || !self::isRegistryMap($registryFields['owners'])) {
				$this->fail();
			}
			$ownerObjects = $registryFields['owners'] instanceof \stdClass
				? self::objectFields($registryFields['owners']) : [];
			$owners = [];
			foreach ($ownerObjects as $ownerId => $ownerObject) {
				if (!\is_string($ownerId) || !\preg_match('/^[a-f0-9]{64}$/D', $ownerId)
					|| !$ownerObject instanceof \stdClass) {
					$this->fail();
				}
				$ownerFields = \get_object_vars($ownerObject);
				$legacy = \array_key_exists('legacy', $ownerFields);
				$required = ['identity', 'dev', 'ino', 'children'];
				$optional = [];
				if ($legacy) {
					$required[] = 'legacy';
					$required[] = 'parent';
				}
				$ownerFields = self::requireFields($ownerObject, $required, $optional);
				if (!\is_string($ownerFields['identity']) || self::Identity($ownerFields['identity']) !== $ownerId
					|| !\is_int($ownerFields['dev']) || $ownerFields['dev'] < 0
					|| !\is_int($ownerFields['ino']) || $ownerFields['ino'] < 0
					|| !self::isRegistryMap($ownerFields['children'])) {
					$this->fail();
				}
				if ($legacy) {
					if (!\is_string($ownerFields['legacy'])) {
						$this->fail();
					}
					$this->validateMapSource('legacy', $ownerFields['legacy'], $ownerFields['identity'], '');
					$parentFields = self::requireFields($ownerFields['parent'], ['dev', 'ino']);
					if (!\is_int($parentFields['dev']) || $parentFields['dev'] < 0
						|| !\is_int($parentFields['ino']) || $parentFields['ino'] < 0) {
						$this->fail();
					}
					$ownerFields['parent'] = $parentFields;
				}
				$children = [];
				$childObjects = $ownerFields['children'] instanceof \stdClass
					? self::objectFields($ownerFields['children']) : [];
				foreach ($childObjects as $childId => $childObject) {
					if (!\is_string($childId) || !\preg_match('/^[a-f0-9]{64}$/D', $childId)
						|| !$childObject instanceof \stdClass) {
						$this->fail();
					}
					$childFields = \get_object_vars($childObject);
					$childLegacy = \array_key_exists('legacy', $childFields);
					$childRequired = ['identity', 'dev', 'ino'];
					if ($childLegacy) {
						$childRequired[] = 'legacy';
					}
					$childFields = self::requireFields($childObject, $childRequired);
					if (!\is_string($childFields['identity'])
						|| self::Identity($ownerFields['identity'], $childFields['identity']) !== $childId
						|| !\is_int($childFields['dev']) || $childFields['dev'] < 0
						|| !\is_int($childFields['ino']) || $childFields['ino'] < 0) {
						$this->fail();
					}
					if ($childLegacy) {
						if (!\is_string($childFields['legacy'])) {
							$this->fail();
						}
						$this->validateMapSource('legacy', $childFields['legacy'], $ownerFields['identity'], $childFields['identity']);
					}
					$children[$childId] = $childFields;
				}
				$ownerFields['children'] = $children;
				$owners[$ownerId] = $ownerFields;
			}
			$m9 = \array_key_exists('m9', $registryFields) ? $this->validateM9Metadata($registryObject->m9) : null;
		} catch (\Throwable $error) {
			$this->fail();
		}
		return ['owners' => $owners, 'm9' => $m9];
	}

	/** Bounded directory enumeration for the unlocked metadata-only preflight. */
	private function preflightNames(string $path) : array
	{
		$before = $this->directory($path);
		$handle = @\opendir($path);
		if (!$handle) {
			$this->fail();
		}
		$names = [];
		try {
			while (false !== ($name = \readdir($handle))) {
				if ('.' === $name || '..' === $name) {
					continue;
				}
				$names[] = $name;
				if (\count($names) > self::MAX_PREFLIGHT_ENTRIES) {
					$this->fail();
				}
			}
		} finally {
			\closedir($handle);
		}
		$after = $this->directory($path);
		if (!self::sameFileStat($before, $after)) {
			$this->fail();
		}
		\sort($names, SORT_STRING);
		return $names;
	}

	private function existingRegularFileStat(string $path) : ?array
	{
		\clearstatcache(true, $path);
		$stat = @\lstat($path);
		if (false === $stat) {
			if (@\is_link($path)) {
				$this->fail();
			}
			return null;
		}
		$stat = $this->stat($path);
		if (0100000 !== ($stat['mode'] & 0170000) || 1 !== $stat['nlink']) {
			$this->fail();
		}
		return $stat;
	}

	private function scanLegacyRoots(?array $baseStat) : array
	{
		if (null === $baseStat) {
			return [];
		}
		$roots = [];
		$baseDevice = $baseStat['dev'];
		$names = $this->preflightNames($this->base);
		foreach ($names as $domain) {
			if ('__nobody__' === $domain || '.signme-locks' === $domain) {
				$reserved = $this->directory($this->base.'/'.$domain);
				if ($reserved['dev'] !== $baseDevice || !$this->privatePermissions($this->base.'/'.$domain, $reserved)) {
					$this->fail();
				}
				$this->inspectMetadataTree($this->base.'/'.$domain, $baseDevice, 0);
				continue;
			}
			if (\in_array($domain, ['cfg', 'data', 'files'], true) || '.' === $domain[0]
				|| !\preg_match('//u', $domain) || \strlen($domain) > 255) {
				$this->fail();
			}
			$domainPath = $this->base.'/'.$domain;
			$domainStat = $this->directory($domainPath);
			if ($domainStat['dev'] !== $baseDevice || !$this->privatePermissions($domainPath, $domainStat)) {
				$this->fail();
			}
			$locals = $this->preflightNames($domainPath);
			if (!$locals) {
				$this->fail();
			}
			foreach ($locals as $local) {
				if ('' === $local || '.' === $local[0] || \strlen($local) > 255 || !\preg_match('//u', $local)) {
					$this->fail();
				}
				$relative = $domain.'/'.$local;
				$rootPath = $this->base.'/'.$relative;
				$rootStat = $this->directory($rootPath);
				if ($rootStat['dev'] !== $baseDevice || !$this->privatePermissions($rootPath, $rootStat)) {
					$this->fail();
				}
				$roots[$relative] = $rootStat;
			}
			$domainAfter = $this->directory($domainPath);
			if (!self::sameFileStat($domainStat, $domainAfter)) {
				$this->fail();
			}
		}
		return $roots;
	}

	private function inspectMetadataTree(string $path, int $device, int $depth) : void
	{
		if ($depth > self::MAX_PREFLIGHT_DEPTH || ++$this->preflightObjects > self::MAX_PREFLIGHT_ENTRIES) {
			$this->fail();
		}
		$before = $this->stat($path, $device);
		if (0040000 !== ($before['mode'] & 0170000) || !$this->privatePermissions($path, $before)) {
			$this->fail();
		}
		$names = $this->preflightNames($path);
		foreach ($names as $name) {
			if ('' === $name || '.' === $name || '..' === $name || \strlen($name) > 255 || !\preg_match('//u', $name)) {
				$this->fail();
			}
			$itemPath = $path.'/'.$name;
			$item = $this->stat($itemPath, $device);
			if (!$this->privatePermissions($itemPath, $item)) {
				$this->fail();
			}
			++$this->preflightObjects;
			if ($this->preflightObjects > self::MAX_PREFLIGHT_ENTRIES) {
				$this->fail();
			}
			if (0040000 === ($item['mode'] & 0170000)) {
				$this->inspectMetadataTree($itemPath, $device, $depth + 1);
			} else if (0100000 !== ($item['mode'] & 0170000)) {
				$this->fail();
			}
			$itemAfter = $this->stat($itemPath, $device);
			if (!self::sameFileStat($item, $itemAfter)) {
				$this->fail();
			}
		}
		$after = $this->stat($path, $device);
		if (!self::sameFileStat($before, $after)) {
			$this->fail();
		}
	}

	private function reconcileMigrationMap(array $map, ?array $registry, array $legacyRoots, ?array $namespaceStat) : void
	{
		$mappedLegacyRoots = $expectedNativeRoots = [];
		if (null === $registry) {
			foreach ($map as $id => $owner) {
				if ('legacy' !== $owner['layout']) {
					$this->fail();
				}
				$mappedLegacyRoots[] = $owner['source'];
				foreach ($owner['children'] as $child) {
					if ('legacy' !== $child['layout']) {
						$this->fail();
					}
				}
			}
		} else {
			$registryOwners = $registry['owners'];
			$mapIds = \array_keys($map);
			$registryIds = \array_keys($registryOwners);
			\sort($mapIds, SORT_STRING);
			\sort($registryIds, SORT_STRING);
			if ($mapIds !== $registryIds) {
				$this->fail();
			}
			foreach ($map as $id => $owner) {
				$record = $registryOwners[$id];
				if ($record['identity'] !== $owner['identity']) {
					$this->fail();
				}
				$recordLayout = isset($record['legacy']) ? 'legacy' : 'v2';
				$recordSource = isset($record['legacy']) ? $record['legacy'] : $id;
				if ($owner['layout'] !== $recordLayout || $owner['source'] !== $recordSource) {
					$this->fail();
				}
				if ('legacy' === $recordLayout) {
					$mappedLegacyRoots[] = $record['legacy'];
				} else {
					$expectedNativeRoots[] = $id;
				}
				$mapChildIds = \array_keys($owner['children']);
				$registryChildIds = \array_keys($record['children']);
				\sort($mapChildIds, SORT_STRING);
				\sort($registryChildIds, SORT_STRING);
				if ($mapChildIds !== $registryChildIds) {
					$this->fail();
				}
				foreach ($owner['children'] as $childId => $child) {
					$childRecord = $record['children'][$childId];
					if ($child['identity'] !== $childRecord['identity']) {
						$this->fail();
					}
					$childLayout = isset($childRecord['legacy']) ? 'legacy' : 'v2';
					$childSource = isset($childRecord['legacy']) ? $childRecord['legacy'] : $childId;
					if ($child['layout'] !== $childLayout || $child['source'] !== $childSource) {
						$this->fail();
					}
				}
			}
		}
		\sort($mappedLegacyRoots, SORT_STRING);
		$physicalLegacyRoots = \array_keys($legacyRoots);
		\sort($physicalLegacyRoots, SORT_STRING);
		if ($mappedLegacyRoots !== $physicalLegacyRoots) {
			$this->fail();
		}

		$actualNativeRoots = [];
		if (null !== $namespaceStat) {
			foreach ($this->preflightNames($this->namespace) as $name) {
				if (\in_array($name, ['.identity.json', '.identity.lock'], true)) {
					continue;
				}
				if (!\preg_match('/^[a-f0-9]{64}$/D', $name)) {
					$this->fail();
				}
				$rootPath = $this->namespace.'/'.$name;
				$rootStat = $this->directory($rootPath);
				if ($rootStat['dev'] !== $namespaceStat['dev'] || !$this->privatePermissions($rootPath, $rootStat)) {
					$this->fail();
				}
				$actualNativeRoots[] = $name;
			}
		}
		\sort($expectedNativeRoots, SORT_STRING);
		\sort($actualNativeRoots, SORT_STRING);
		if ($expectedNativeRoots !== $actualNativeRoots) {
			$this->fail();
		}

		$physical = [];
		foreach ($map as $id => $owner) {
			$record = null === $registry ? null : $registry['owners'][$id];
			$ownerPath = 'legacy' === $owner['layout']
				? $this->base.'/'.$owner['source']
				: $this->namespace.'/'.$id;
			$rootDevice = 'legacy' === $owner['layout']
				? ($this->directory($this->base)['dev'])
				: ($namespaceStat['dev'] ?? -1);
			$rootStat = $this->directory($ownerPath);
			if ($rootStat['dev'] !== $rootDevice || !$this->privatePermissions($ownerPath, $rootStat)) {
				$this->fail();
			}
			$this->addPhysicalRoot($rootStat, $physical);
			if (null !== $record) {
				if ($record['dev'] !== $rootStat['dev'] || $record['ino'] !== $rootStat['ino']) {
					$this->fail();
				}
				if (isset($record['legacy'])) {
					$parentPath = $this->base.'/'.\dirname($record['legacy']);
					$parentStat = $this->directory($parentPath);
					if ($record['parent']['dev'] !== $parentStat['dev'] || $record['parent']['ino'] !== $parentStat['ino']
						|| $parentStat['dev'] !== $rootDevice) {
						$this->fail();
					}
				}
			}

			$legacyChildren = $nativeChildren = [];
			foreach ($owner['children'] as $childId => $child) {
				if ('legacy' === $child['layout']) {
					$legacyChildren[$child['source']] = $childId;
				} else {
					$nativeChildren[$childId] = $childId;
				}
			}
			$rootNames = $this->preflightNames($ownerPath);
			$seenLegacyChildren = [];
			$hasChildNamespace = false;
			foreach ($rootNames as $name) {
				$itemPath = $ownerPath.'/'.$name;
				$itemStat = $this->stat($itemPath, $rootDevice);
				$isDirectory = 0040000 === ($itemStat['mode'] & 0170000);
				if ('sign_me' === $name || '.pending' === $name || '.identity.json' === $name
					|| '.identity.lock' === $name || \preg_match('/^\.identity-/', $name)) {
					$this->fail();
				}
				if ('.accounts-v2' === $name) {
					if (!$nativeChildren || !$isDirectory) {
						$this->fail();
					}
					$hasChildNamespace = true;
					$childStat = $this->directory($itemPath);
					if (!$this->privatePermissions($itemPath, $childStat)) {
						$this->fail();
					}
					$actualChildren = $this->preflightNames($itemPath);
					$expectedChildren = \array_keys($nativeChildren);
					\sort($actualChildren, SORT_STRING);
					\sort($expectedChildren, SORT_STRING);
					if ($actualChildren !== $expectedChildren) {
						$this->fail();
					}
				} else if (\in_array($name, self::MAIN_DIRS, true)) {
					if (!$isDirectory) {
						$this->fail();
					}
				} else if (isset($legacyChildren[$name])) {
					if (!$isDirectory) {
						$this->fail();
					}
					$seenLegacyChildren[$name] = true;
				} else if ($isDirectory) {
					$this->fail();
				}
			}
			if (\count($seenLegacyChildren) !== \count($legacyChildren)) {
				$this->fail();
			}
			if ($nativeChildren && !$hasChildNamespace) {
				$this->fail();
			}
			foreach ($owner['children'] as $childId => $child) {
				$childPath = 'legacy' === $child['layout']
					? $ownerPath.'/'.$child['source'] : $ownerPath.'/.accounts-v2/'.$childId;
				$childStat = $this->directory($childPath);
				if ($childStat['dev'] !== $rootDevice || !$this->privatePermissions($childPath, $childStat)) {
					$this->fail();
				}
				$this->addPhysicalRoot($childStat, $physical);
				if (null !== $record) {
					$childRecord = $record['children'][$childId];
					if ($childRecord['dev'] !== $childStat['dev'] || $childRecord['ino'] !== $childStat['ino']) {
						$this->fail();
					}
				}
			}
			$this->inspectMetadataTree($ownerPath, $rootDevice, 0);
		}
	}

	private function addPhysicalRoot(array $stat, array &$physical) : void
	{
		$key = $stat['dev'].':'.$stat['ino'];
		if (isset($physical[$key])) {
			$this->fail();
		}
		$physical[$key] = true;
	}

	/** No links, special files, cross-device objects or multiply-linked files. */
	private function stat(string $path, ?int $device = null, bool $allowMissing = false) : ?array
	{
		$this->inspected = $path;
		\clearstatcache(true, $path);
		$stat = @\lstat($path);
		$isDirectory = $stat && 0040000 === ($stat['mode'] & 0170000);
		if (!$stat || !\in_array($stat['mode'] & 0170000, [0040000, 0100000], true)
			|| (null !== $device && $stat['dev'] !== $device)
			|| (0100000 === ($stat['mode'] & 0170000) && 1 !== $stat['nlink'])
			|| ($isDirectory ? !$this->readableDirectory($path) : !\is_readable($path))) {
			$this->fail(match (true) {
				!$stat => 'An object is missing',
				!\in_array($stat['mode'] & 0170000, [0040000, 0100000], true)
					=> 'An object is neither a file nor a directory, for example a socket that GnuPG left behind',
				null !== $device && $stat['dev'] !== $device => 'An object is on another filesystem than its account',
				!$isDirectory && 1 !== $stat['nlink'] => 'A file has more than one name (hard link), for example a lock that GnuPG left behind',
				default => 'An object can not be read by this system user'
			});
		}
		if (!$this->assertWindowsAcl($path, $allowMissing)) {
			return null;
		}
		return $stat;
	}

	private function readableDirectory(string $path) : bool
	{
		if ('Windows' === PHP_OS_FAMILY) {
			$handle = @\opendir($path);
			if (!$handle) {
				return false;
			}
			\closedir($handle);
			return true;
		}
		return \is_readable($path);
	}

	/** Windows chmod mode bits are synthetic; verify the actual ACL chain instead. */
	private function privatePermissions(string $path, array $stat) : bool
	{
		if ('Windows' === PHP_OS_FAMILY) {
			// stat() invokes the ACL verifier for this exact object and its ancestors.
			return true;
		}
		$type = $stat['mode'] & 0170000;
		$ownerRead = 0040000 === $type ? 00500 : 00400;
		return 0 === ($stat['mode'] & 0077) && $ownerRead === ($stat['mode'] & $ownerRead);
	}

	/** ACL verification is part of the storage boundary, not a launcher trust marker. */
	private function assertWindowsAcl(string $path, bool $allowMissing = false) : bool
	{
		if ('Windows' !== PHP_OS_FAMILY) {
			return true;
		}
		if ($this->localDemoRoot && $this->isLocalDemoPath($path, $allowMissing)) {
			return true;
		}
		$key = \strtolower(\str_replace('/', '\\', $path));
		if ($allowMissing && isset(self::$windowsAclAbsentVerified[$key])) {
			return false;
		}
		if (isset(self::$windowsAclVerified[$key])) {
			return true;
		}
		$result = $this->runWindowsAclHelper($allowMissing ? 'VerifyStoragePathOrMissing' : 'VerifyStoragePath', $path);
		if ('MISSING' === $result && $allowMissing) {
			// The verified private parent ACL is stable for this PHP request and
			// prevents untrusted identities from creating or replacing the leaf.
			self::$windowsAclAbsentVerified[$key] = true;
			return false;
		}
		if ('OK' !== $result) {
			$this->fail();
		}
		// PHP request state is reset between requests; protected ACLs prevent
		// untrusted identities from changing this validated path during one request.
		self::$windowsAclVerified[$key] = true;
		return true;
	}

	/**
	 * The local visual demo owns a disposable, marker-validated workspace. Under
	 * PHP's loopback development server only, that workspace may skip repeated
	 * PowerShell ACL subprocesses. Production requests keep the full ACL policy.
	 */
	private function detectLocalDemoRoot(string $path) : ?string
	{
		if ('Windows' !== PHP_OS_FAMILY || 'cli-server' !== PHP_SAPI
			|| !\defined('PETUJA_LOCAL_DEMO_ROOT') || !\defined('PETUJA_LOCAL_DEMO_MARKER_CONTENTS')
			|| !\defined('APP_DATA_FOLDER_PATH')) {
			return null;
		}
		$serverAddress = $_SERVER['SERVER_ADDR'] ?? '';
		$remoteAddress = $_SERVER['REMOTE_ADDR'] ?? '';
		if (!\in_array($remoteAddress, ['127.0.0.1', '::1'], true)
			|| ('' !== $serverAddress && !\in_array($serverAddress, ['127.0.0.1', '::1'], true))) {
			return null;
		}

		$rootPath = (string) \constant('PETUJA_LOCAL_DEMO_ROOT');
		$root = @\realpath($rootPath);
		$rootInfo = false === $root ? false : @\lstat($rootPath);
		if (false === $root || !$rootInfo || 0040000 !== ($rootInfo['mode'] & 0170000) || @\is_link($rootPath)) {
			return null;
		}
		$markerPath = $root.'\\.petuja-email-demo-root.json';
		$markerInfo = @\lstat($markerPath);
		if (!$markerInfo || 0100000 !== ($markerInfo['mode'] & 0170000) || @\is_link($markerPath)
			|| 2048 < $markerInfo['size']
			|| @\file_get_contents($markerPath) !== (string) \constant('PETUJA_LOCAL_DEMO_MARKER_CONTENTS')) {
			return null;
		}
		$dataRoot = @\realpath((string) \constant('APP_DATA_FOLDER_PATH'));
		if (false === $dataRoot || !$this->sameWindowsPath($root, $dataRoot)) {
			return null;
		}

		$this->localDemoRoot = $root;
		if (!$this->isLocalDemoPath($path, true)) {
			$this->localDemoRoot = null;
			return null;
		}
		return $root;
	}

	private function sameWindowsPath(string $left, string $right) : bool
	{
		return \strtolower(\rtrim(\str_replace('/', '\\', $left), '\\'))
			=== \strtolower(\rtrim(\str_replace('/', '\\', $right), '\\'));
	}

	private function isLocalDemoPath(string $path, bool $allowMissing = false) : bool
	{
		if (!$this->localDemoRoot) {
			return false;
		}
		$root = \rtrim(\str_replace('/', '\\', $this->localDemoRoot), '\\');
		$resolved = @\realpath($path);
		if (false === $resolved) {
			if (!$allowMissing) {
				return false;
			}
			$parent = @\realpath(\dirname($path));
			if (false === $parent) {
				return false;
			}
			$resolved = \rtrim(\str_replace('/', '\\', $parent), '\\').'\\'.\basename($path);
		}
		$resolved = \str_replace('/', '\\', $resolved);
		$prefix = $root.'\\';
		if (0 !== \stripos($resolved, $prefix)) {
			return false;
		}

		$current = $resolved;
		while (!$this->sameWindowsPath($current, $root)) {
			\clearstatcache(true, $current);
			$stat = @\lstat($current);
			if (!$stat) {
				if (!$allowMissing) {
					return false;
				}
				$current = \dirname($current);
				continue;
			}
			$type = $stat['mode'] & 0170000;
			if (!\in_array($type, [0040000, 0100000], true) || @\is_link($current)) {
				return false;
			}
			$current = \dirname($current);
		}
		return true;
	}

	private function runWindowsAclHelper(string $operation, string $path) : ?string
	{
		if (!\function_exists('proc_open')) {
			return null;
		}
		$systemRoot = \getenv('SystemRoot');
		$canonicalRoot = false === $systemRoot ? false : @\realpath($systemRoot);
		$powerShell = false === $canonicalRoot ? false
			: @\realpath($canonicalRoot.'\\System32\\WindowsPowerShell\\v1.0\\powershell.exe');
		if (false === $powerShell || !\is_file($powerShell)
			|| 0 !== \stripos($powerShell, \rtrim($canonicalRoot, '\\\/').'\\')) {
			return null;
		}
		$environment = \getenv();
		if (!\is_array($environment)) {
			return null;
		}
		$environment['SystemRoot'] = $canonicalRoot;
		$environment['PSModulePath'] = $canonicalRoot.'\\System32\\WindowsPowerShell\\v1.0\\Modules';
		$helper = __DIR__.'/accountpath-acl.ps1';
		$command = [
			$powerShell, '-NoLogo', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass',
			'-File', $helper, '-Operation', $operation, '-Path', $path
		];
		if (isset($this->base)) {
			$command[] = '-PrivateBase';
			$command[] = \dirname($this->base);
		}
		$process = @\proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment, ['bypass_shell' => true]);
		if (!\is_resource($process)) {
			return null;
		}
		$stdout = \stream_get_contents($pipes[1]);
		$stderr = \stream_get_contents($pipes[2]);
		\fclose($pipes[1]);
		\fclose($pipes[2]);
		$status = \proc_close($process);
		$result = \trim($stdout);
		return 0 === $status && \in_array($result, ['OK', 'MISSING'], true) ? $result : null;
	}

	/** Validate an offline ownership map with the Windows ACL policy. */
	public static function CheckPrivateFile(string $path) : void
	{
		if ('Windows' !== PHP_OS_FAMILY) {
			return;
		}
		$instance = new self(\dirname($path), false, true);
		if ('OK' !== $instance->runWindowsAclHelper('VerifyPrivateFile', $path)) {
			$instance->fail();
		}
	}

	private function directory(string $path) : array
	{
		$stat = $this->stat($path);
		if (0040000 !== ($stat['mode'] & 0170000)
			|| ('Windows' !== PHP_OS_FAMILY && !\is_executable($path))) {
			$this->fail();
		}
		return $stat;
	}

	private function names(string $path) : array
	{
		// SQLite creates and removes its journal beside the address book while others list the directory
		for ($try = 1; $try < 5; ++$try) {
			$names = $this->listNames($path);
			if (null !== $names) {
				return $names;
			}
			\usleep(2000 * $try);
		}
		return $this->listNames($path) ?? $this->fail();
	}

	/** Returns null when the directory was changed meanwhile */
	private function listNames(string $path) : ?array
	{
		$before = $this->directory($path);
		$handle = @\opendir($path);
		if (false === $handle) {
			$this->fail();
		}
		$names = [];
		try {
			while (false !== ($name = \readdir($handle))) {
				if ('.' !== $name && '..' !== $name) {
					if (\count($names) >= self::MAX_PREFLIGHT_ENTRIES) {
						$this->fail();
					}
					$names[] = $name;
				}
			}
		} finally {
			\closedir($handle);
		}
		$after = $this->directory($path);
		return self::sameFileStat($before, $after) ? $names : null;
	}

	private function mkdir(string $path) : void
	{
		if (!\file_exists($path) && !\is_link($path) && !@\mkdir($path, 0700)) {
			// Another worker may have created the same directory. Validate it
			// below exactly as an existing object; links and unsafe modes fail.
			\clearstatcache(true, $path);
		}
		$stat = $this->directory($path);
		if ($this->nativeOnly && !$this->privatePermissions($path, $stat)) {
			$this->fail();
		}
	}

	/** Every caller participates in the gate. Offline publication never waits. */
	private function locked(callable $callback, bool $offline = false)
	{
		if ($this->preflightOnly) {
			$this->fail();
		}
		if (isset(self::$gates[$this->namespace])) {
			if ($offline) {
				$this->fail();
			}
			return $callback();
		}
		// Check acceptance before mkdir, lock-file creation/chmod, or a callback
		// that can initialize or recover the registry.
		$this->assertRuntimeAuthority(null, !$offline);
		$newBase = !\file_exists($this->base) && !\is_link($this->base);
		$newNamespace = !\file_exists($this->namespace) && !\is_link($this->namespace);
		$this->mkdir($this->base);
		$this->mkdir($this->namespace);
		if (($newBase || $newNamespace) && \function_exists('fsync')) {
			$this->syncDirectory(\dirname($this->namespace));
		}
		$namespaceStat = $this->directory($this->namespace);
		if (!$this->privatePermissions($this->namespace, $namespaceStat)) {
			$this->fail();
		}
		$path = $this->namespace.'/.identity.lock';
		if (\file_exists($path) || \is_link($path)) {
			$this->stat($path);
		}
		$lock = @\fopen($path, 'c+b');
		if (!$lock || !@\chmod($path, 0600) || !@\flock($lock, LOCK_EX | ($offline ? LOCK_NB : 0))) {
			$lock && \fclose($lock);
			$this->fail();
		}
		try {
			// Recheck the independent marker and its registry binding under the gate.
			$this->assertRuntimeAuthority(null, false);
			self::$gates[$this->namespace] = true;
			$accountLocks = [];
			if ($offline && \is_dir($this->base.'/.signme-locks')) {
				foreach ($this->names($this->base.'/.signme-locks') as $name) {
					$file = $this->base.'/.signme-locks/'.$name;
					$this->stat($file);
					$account = @\fopen($file, 'r+b');
					if (!$account || !@\flock($account, LOCK_EX | LOCK_NB)) {
						$account && \fclose($account);
						$this->fail();
					}
					$accountLocks[] = $account;
				}
			}
			return $callback();
		} finally {
			unset(self::$gates[$this->namespace]);
			foreach ($accountLocks ?? [] as $account) {
				\flock($account, LOCK_UN);
				\fclose($account);
			}
			\flock($lock, LOCK_UN);
			\fclose($lock);
		}
	}

	/** Span resolution and provider-managed I/O without nested account locks. */
	public function Atomic(callable $callback)
	{
		return $this->locked($callback);
	}

	/** Parent paths come from Resolve; reject unexpected leaf objects as well. */
	public function CheckFile(string $path, bool $createParent = false) : void
	{
		if ($this->preflightOnly && $createParent) {
			$this->fail();
		}
		$parent = \dirname($path);
		if (!\file_exists($parent) && !\is_link($parent)) {
			if (!$createParent) {
				// A lookup may name a clean, never-allocated main or child.
				// Confirm traversal of its existing ancestor without provisioning it.
				$ancestor = \dirname($parent);
				while (!\file_exists($ancestor) && !\is_link($ancestor)) {
					$ancestor = \dirname($ancestor);
				}
				$this->directory($ancestor);
				return;
			}
			$this->assertRuntimeAuthority();
			$this->directory(\dirname($parent));
			$this->mkdir($parent);
		}
		$parentStat = $this->directory($parent);
		\clearstatcache(true, $path);
		if (\file_exists($path) || \is_link($path)) {
			$stat = $this->stat($path, $parentStat['dev'], true);
			if (null === $stat) {
				return;
			}
			if (0100000 !== ($stat['mode'] & 0170000)) {
				$this->fail();
			}
		}
	}

	private function read() : array
	{
		if (\file_exists($this->namespace.'/.pending') || \is_link($this->namespace.'/.pending')) {
			$this->fail();
		}
		$path = $this->namespace.'/.identity.json';
		if (!\file_exists($path) && !\is_link($path)) {
			$unexpectedNamespaceEntry = false;
			foreach ($this->names($this->namespace) as $name) {
				$unexpectedNamespaceEntry = $unexpectedNamespaceEntry || '.identity.lock' !== $name;
			}
			if ($this->legacyRoots() || $unexpectedNamespaceEntry) {
				$this->fail();
			}
			$state = ['version' => 2, 'owners' => []];
			return $state;
		}
		$stat = $this->stat($path);
		if (0100000 !== ($stat['mode'] & 0170000) || $stat['size'] > self::MAX_REGISTRY_BYTES
			|| !$this->privatePermissions($path, $stat)) {
			$this->fail();
		}
		try {
			[$contents, $readStat] = $this->readPrivateControlFile($path, self::MAX_REGISTRY_BYTES);
			if (!self::sameFileStat($stat, $readStat)) {
				$this->fail();
			}
			$strictState = self::decodeJsonStrict($contents, self::MAX_REGISTRY_BYTES);
			$strictFields = self::requireFields($strictState, ['version', 'owners'], ['m9']);
			if (!self::isRegistryMap($strictFields['owners'])) {
				$this->fail();
			}
			if (\array_key_exists('m9', $strictFields)) {
				$this->validateM9Metadata($strictState->m9);
			}
			unset($strictState, $strictFields);
			$state = \json_decode($contents, true, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
			unset($contents);
		} catch (\Throwable $error) {
			$this->fail();
		}
		if (2 !== ($state['version'] ?? null) || !\is_array($state['owners'] ?? null)) {
			$this->fail();
		}
		if ($this->nativeOnly) {
			// Reject a legacy binding before validateOwner can inspect its path.
			foreach ($state['owners'] as $owner) {
				if (!\is_array($owner) || \array_key_exists('legacy', $owner)
					|| !\is_array($owner['children'] ?? null)) {
					$this->fail();
				}
				foreach ($owner['children'] as $child) {
					if (!\is_array($child) || \array_key_exists('legacy', $child)) {
						$this->fail();
					}
				}
			}
		}
		try {
			self::assertBindingLimit($state['owners']);
			if (null !== $this->acceptanceAuthority) {
				self::assertRuntimeBindingLimit($state['owners']);
			}
		} catch (\Throwable $error) {
			$this->fail();
		}
		$legacy = [];
		$allocating = false;
		$deleting = false;
		foreach ($state['owners'] as $id => $owner) {
			if (!\is_array($owner) || self::Identity($owner['identity'] ?? '') !== $id) {
				$this->fail();
			}
			$this->validateOwner($owner, true);
			$allocating = $allocating || isset($owner['allocating']);
			$deleting = $deleting || isset($owner['deleting']);
			foreach ($owner['children'] as $child) {
				$allocating = $allocating || isset($child['allocating']);
			}
			if (isset($owner['legacy'])) {
				$legacy[] = $owner['legacy'];
			}
		}
		$actual = \array_keys($this->legacyRoots());
		\sort($legacy);
		\sort($actual);
		if ($legacy !== $actual) {
			$this->fail();
		}
		foreach ($this->names($this->namespace) as $name) {
			if (($allocating || $deleting) && \preg_match('/^\.identity-[a-f0-9]{24}$/D', $name)) {
				continue;
			}
			if (!\in_array($name, ['.identity.lock', '.identity.json'], true)
				&& (!isset($state['owners'][$name]) || isset($state['owners'][$name]['legacy']))) {
				$this->fail();
			}
		}
		if ($allocating) {
			$fresh = [];
			foreach ($state['owners'] as $id => &$owner) {
				if (!isset($owner['legacy'])) {
					$fresh[] = $id;
				}
				if (isset($owner['allocating'])) {
					$this->finishAllocation($this->namespace, $id, $owner);
				}
				foreach ($owner['children'] as $childId => &$child) {
					if (isset($child['allocating'])) {
						$this->finishAllocation($this->path($owner).'/.accounts-v2', $childId, $child);
					}
				}
				unset($child);
				$this->validateOwner($owner);
			}
			unset($owner);
			$temps = $this->metadataTemps(true, $fresh);
			$this->removeTemps($temps, \function_exists('fsync'));
			$this->save($state, \function_exists('fsync'));
		} else if ($deleting) {
			$fresh = [];
			foreach ($state['owners'] as $id => $owner) {
				if (!isset($owner['legacy'])) {
					$fresh[] = $id;
				}
			}
			$temps = $this->metadataTemps(true, $fresh);
			if ($temps) {
				// Keep the committed exact-scope deletion marker until its retry
				// succeeds; scratch is never authoritative account state.
				$this->removeTemps($temps);
			}
		}
		return $state;
	}

	/** Atomic metadata publication. A torn/missing receipt always blocks. */
	private function save(array $state, bool $durable = false) : void
	{
		try {
			self::assertBindingLimit($state['owners'] ?? []);
		} catch (\Throwable $error) {
			$this->fail();
		}
		// Every registry writer must retain the immutable accepted M9 tuple.
		$this->assertRuntimeAuthority($state);
		// Directory metadata flushes do not replace flushing the registry file.
		// Refuse durable state transitions before creating or replacing anything
		// when this PHP build cannot sync the file contents.
		if ($durable && !\function_exists('fsync')) {
			$this->fail();
		}
		$data = \json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
		if (\strlen($data) > self::MAX_REGISTRY_BYTES) {
			$this->fail();
		}
		$temp = $this->namespace.'/.identity-'.\bin2hex(\random_bytes(12));
		$handle = @\fopen($temp, 'xb');
		if (!$handle) {
			$this->fail();
		}
		try {
			if (!\chmod($temp, 0600) || \fwrite($handle, $data) !== \strlen($data) || !\fflush($handle)
				|| (\function_exists('fsync') && !\fsync($handle))) {
				$this->fail();
			}
		} finally {
			\fclose($handle);
		}
		if (!@\rename($temp, $this->namespace.'/.identity.json')) {
			$this->fail();
		}
		if ($durable) {
			$this->syncDirectory();
		}
	}

	private function syncDirectory(?string $path = null) : void
	{
		if ('Windows' === PHP_OS_FAMILY) {
			// FlushFileBuffers is attempted through a native directory handle. Windows
			// documents the API's flush behavior, not stronger crash-durability guarantees.
			if ('OK' !== $this->runWindowsAclHelper('SyncDirectory', $path ?? $this->namespace)) {
				$this->fail();
			}
			return;
		}
		$handle = @\fopen($path ?? $this->namespace, 'r');
		if (!$handle) {
			$this->fail();
		}
		try {
			if (!\function_exists('fsync') || !@\fsync($handle)) {
				$this->fail();
			}
		} finally {
			\fclose($handle);
		}
	}

	/** List only directory metadata, never infer account identity from a name. */
	private function legacyRoots() : array
	{
		$roots = [];
		$device = $this->directory($this->base)['dev'];
		foreach ($this->names($this->base) as $domain) {
			if (\in_array($domain, ['.signme-locks', '__nobody__'], true)) {
				$this->directory($this->base.'/'.$domain);
				continue;
			}
			if ($this->nativeOnly) {
				// No legacy namespace is opened or adopted by a fresh installation.
				$this->fail();
			}
			if (\in_array($domain, ['cfg', 'data', 'files'], true)) {
				$this->fail();
			}
			$this->stat($this->base.'/'.$domain, $device);
			foreach ($this->names($this->base.'/'.$domain) as $local) {
				$relative = $domain.'/'.$local;
				$this->stat($this->base.'/'.$relative, $device);
				$roots[$relative] = $this->directory($this->base.'/'.$relative);
			}
		}
		return $roots;
	}

	private function path(array $owner) : string
	{
		return isset($owner['legacy']) ? $this->base.'/'.$owner['legacy']
			: $this->namespace.'/'.self::Identity($owner['identity']);
	}

	private function checkReceipt(string $path, array $receipt) : void
	{
		$stat = $this->directory($path);
		if (($receipt['dev'] ?? null) !== $stat['dev'] || ($receipt['ino'] ?? null) !== $stat['ino']
			|| ($this->nativeOnly && !$this->privatePermissions($path, $stat))) {
			$this->fail();
		}
	}

	private function validateOwner(array $owner, bool $allowAllocating = false) : void
	{
		if (isset($owner['allocating'])) {
			if (!$allowAllocating || isset($owner['legacy']) || [] !== ($owner['children'] ?? null)) {
				$this->fail();
			}
			$this->checkAllocation($this->namespace, self::Identity($owner['identity']), $owner);
			return;
		}
		if (isset($owner['legacy'])) {
			$this->relative($owner['legacy'], 2);
			$this->checkReceipt($this->base.'/'.\dirname($owner['legacy']), $owner['parent'] ?? []);
			if (($owner['parent']['dev'] ?? null) !== $this->directory($this->base)['dev']) {
				$this->fail();
			}
		}
		$path = $this->path($owner);
		$this->checkReceipt($path, $owner);
		$device = $this->directory(isset($owner['legacy']) ? $this->base : $this->namespace)['dev'];
		if ($owner['dev'] !== $device) {
			$this->fail();
		}
		if (!\is_array($owner['children'] ?? null)) {
			$this->fail();
		}
		if (isset($owner['deleting'])) {
			$target = $owner['deleting'];
			if (!\is_array($target) || ['child'] !== \array_keys($target) || !\is_string($target['child'])
				|| ('' !== $target['child'] && !isset($owner['children'][self::Identity($owner['identity'], $target['child'])]))) {
				$this->fail();
			}
		}
		$legacyChildren = [];
		$hasNativeChildren = false;
		foreach ($owner['children'] as $id => $child) {
			if (self::Identity($owner['identity'], $child['identity'] ?? '') !== $id) {
				$this->fail();
			}
			if (isset($child['legacy'])) {
				$this->relative($child['legacy'], 1);
				$legacyChildren[] = $child['legacy'];
			} else {
				$hasNativeChildren = true;
			}
			if (isset($child['allocating'])) {
				if (!$allowAllocating || isset($child['legacy'])) {
					$this->fail();
				}
				$this->checkAllocation($path.'/.accounts-v2', $id, $child);
			} else {
				$this->checkReceipt($this->childPath($owner, $child), $child);
				if ($child['dev'] !== $device) {
					$this->fail();
				}
			}
		}
		if ($hasNativeChildren) {
			$this->directory($path.'/.accounts-v2');
		}
		foreach ($this->names($path) as $name) {
			if (\str_starts_with($name, 'AddressBook.sqlite-')) {
				\clearstatcache(true, $path.'/'.$name);
				if (!@\lstat($path.'/'.$name)) {
					// The journal of a contact change that has just ended
					continue;
				}
			}
			$stat = $this->stat($path.'/'.$name, $owner['dev']);
			if ('sign_me' === $name || (0040000 === ($stat['mode'] & 0170000)
				&& !\in_array($name, \array_merge(self::MAIN_DIRS, $legacyChildren, ['.accounts-v2']), true))) {
				$this->fail();
			}
		}
		$namespace = $path.'/.accounts-v2';
		if (\file_exists($namespace) || \is_link($namespace)) {
			foreach ($this->names($namespace) as $name) {
				if (!isset($owner['children'][$name]) || isset($owner['children'][$name]['legacy'])) {
					$this->fail();
				}
			}
		}
	}

	private function relative(string $path, int $count) : void
	{
		$parts = \explode('/', $path);
		if (\count($parts) !== $count || \preg_match('/[\\\\\x00-\x1f\x7f]/', $path)
			|| \array_intersect($parts, ['', '.', '..'])) {
			$this->fail();
		}
	}

	private function childPath(array $owner, array $child) : string
	{
		return $this->path($owner).'/'.($child['legacy'] ?? ('.accounts-v2/'.self::Identity($owner['identity'], $child['identity'])));
	}

	/** A lossy path is only a conflict probe, never a source of ownership. */
	private function conflict(string $main, string $child, ?array $receipt) : void
	{
		$parts = \explode('@', $main);
		$domain = \array_pop($parts);
		$path = $this->base.'/'.\MailSo\Base\Utils::SecureFileName($domain ?: 'unknown.tld')
			.'/'.\MailSo\Base\Utils::SecureFileName(\implode('@', $parts) ?: '.unknown');
		if ('' !== $child) {
			$path .= '/'.\MailSo\Base\Utils::SecureFileName($child);
		}
		if (\file_exists($path) || \is_link($path)) {
			if (null === $receipt) {
				$this->fail();
			}
			$this->checkReceipt($path, $receipt);
		}
	}

	public function Resolve(string $main, string $child = '', bool $forDeletion = false, bool $create = true) : string
	{
		$id = self::Identity($main);
		self::Identity($main, $child);
		return $this->locked(function () use ($main, $child, $id, $forDeletion, $create) {
			$state = $this->read();
			$owner = $state['owners'][$id] ?? null;
			$this->conflict($main, '', $owner);
			if (null === $owner) {
				$path = $this->namespace.'/'.$id;
				if (\file_exists($path) || \is_link($path)) {
					$this->fail();
				}
				if (!$create) {
					return $path.('' === $child ? '/' : '/.accounts-v2/'.self::Identity($main, $child).'/');
				}
				$owner = ['identity' => $main, 'children' => [], 'allocating' => $this->allocation($this->namespace, $id)];
				$state['owners'][$id] = $owner;
				$this->save($state, \function_exists('fsync'));
				$this->finishAllocation($this->namespace, $id, $owner);
				$state['owners'][$id] = $owner;
				$this->save($state, \function_exists('fsync'));
			}
			if (!empty($owner['deleting']) && !$forDeletion) {
				$this->fail();
			}
			if ('' === $child) {
				return $this->path($owner).'/';
			}
			$childId = self::Identity($main, $child);
			$record = $owner['children'][$childId] ?? null;
			// Under a bound legacy parent, preserve its native name-alias rules.
			if (isset($owner['legacy'])) {
				$probe = $this->path($owner).'/'.\MailSo\Base\Utils::SecureFileName($child);
				if (\file_exists($probe) || \is_link($probe)) {
					if (null === $record) {
						$this->fail();
					}
					$this->checkReceipt($probe, $record);
				}
			}
			if (null === $record) {
				$parent = $this->path($owner).'/.accounts-v2';
				if (!$create) {
					$path = $parent.'/'.$childId;
					if (\file_exists($path) || \is_link($path)) {
						$this->fail();
					}
					return $path.'/';
				}
				$this->mkdir($parent);
				if (\function_exists('fsync')) {
					$this->syncDirectory($this->path($owner));
				}
				$path = $parent.'/'.$childId;
				if (\file_exists($path) || \is_link($path)) {
					$this->fail();
				}
				$record = ['identity' => $child, 'allocating' => $this->allocation($parent, $childId)];
				$state['owners'][$id]['children'][$childId] = $record;
				$this->save($state, \function_exists('fsync'));
				$this->finishAllocation($parent, $childId, $record);
				$state['owners'][$id]['children'][$childId] = $record;
				$this->save($state, \function_exists('fsync'));
			}
			return $this->childPath($owner, $record).'/';
		});
	}

	public function Owned() : array
	{
		return $this->locked(function () {
			$owners = $this->read()['owners'];
			foreach ($owners as &$owner) {
				if (!empty($owner['deleting'])) {
					$this->fail();
				}
				$owner['path'] = $this->path($owner);
				$owner['childPaths'] = [];
				foreach ($owner['children'] as $child) {
					$owner['childPaths'][] = $this->childPath($owner, $child);
				}
			}
			return $owners;
		});
	}

	/** Clear contents only; root/child reservations must never be unlinked. */
	public function Delete(string $main, string $child = '') : bool
	{
		return $this->locked(function () use ($main, $child) {
			// Destructive operations need durable directory updates even though
			// ordinary storage does not require this operation on every request.
			$this->syncDirectory();
			$state = $this->read();
			$id = self::Identity($main);
			$owner = $state['owners'][$id] ?? null;
			if (null === $owner) {
				$this->fail();
			}
			$path = $this->path($owner);
			$keep = [$path];
			foreach ($owner['children'] as $record) {
				$keep[] = $this->childPath($owner, $record);
			}
			if ('' !== $child) {
				$record = $owner['children'][self::Identity($main, $child)] ?? null;
				if (null === $record) {
					$this->fail();
				}
				$path = $this->childPath($owner, $record);
			}
			$target = ['child' => $child];
			if (isset($owner['deleting']) && $owner['deleting'] !== $target) {
				$this->fail();
			}
			$this->inventory($path, $owner['dev']);
			$state['owners'][$id]['deleting'] = $target;
			$this->save($state, true);
			$this->clear($path, $keep, $owner['dev']);
			unset($state['owners'][$id]['deleting']);
			$this->save($state, true);
			return true;
		});
	}

	private function clear(string $path, array $keep, int $device) : void
	{
		foreach ($this->names($path) as $name) {
			$item = $path.'/'.$name;
			$stat = $this->stat($item, $device);
			if (0040000 === ($stat['mode'] & 0170000)) {
				$this->clear($item, $keep, $device);
				if (!\in_array($item, $keep, true) && '.accounts-v2' !== $name && !@\rmdir($item)) {
					$this->fail();
				}
			} else if (!@\unlink($item)) {
				$this->fail();
			}
		}
		$this->syncDirectory($path);
	}

	/** Provider-selected cleanup stays under the same gate as managed I/O. */
	public function Collect(string $path, int $age) : void
	{
		$this->locked(function () use ($path, $age) {
			if (!\in_array(\basename($path), ['.sessions', '.sign_me', '.files'], true)) {
				$this->fail();
			}
			$parent = $this->directory(\dirname($path));
			if (\file_exists($path) || \is_link($path)) {
				$this->stat($path, $parent['dev']);
				$this->inventory($path, $parent['dev']);
				\MailSo\Base\Utils::RecTimeDirRemove($path, $age);
			}
		});
	}

	/** Read-only offline inventory. This is advisory and does not acquire locks. */
	public function PreviewAdoption(array $map, bool $resume = false) : void
	{
		if ('cli' !== PHP_SAPI || !\is_array($map['accounts'] ?? null)
			|| true !== ($map['authoritative_ownership'] ?? null)) {
			$this->fail();
		}
		$this->directory($this->base);
		$this->preflightAdoption($map, $resume);
	}

	/** Offline only. The map attests ownership; file names do not prove it. */
	public function Adopt(array $map, bool $resume = false) : void
	{
		if ('cli' !== PHP_SAPI || !\function_exists('fsync') || !\is_array($map['accounts'] ?? null)
			|| true !== ($map['authoritative_ownership'] ?? null)) {
			$this->fail();
		}
		$this->assertRuntimeAuthority();
		if (null !== $this->acceptanceAuthority) {
			$this->fail();
		}
		$this->locked(function () use ($map, $resume) {
			$this->syncDirectory();
			[$state, $temps] = $this->preflightAdoption($map, $resume);
			$pending = $this->namespace.'/.pending';
			if (!$resume) {
				$handle = @\fopen($pending, 'xb');
				if (!$handle || !\chmod($pending, 0600) || !\fflush($handle) || !\fsync($handle)) {
					$handle && \fclose($handle);
					$this->fail();
				}
				\fclose($handle);
			}
			$this->syncDirectory();
			$this->removeTemps($temps);
			$this->save($state, true);
			if (!\unlink($pending)) {
				$this->fail();
			}
			$this->syncDirectory();
		}, true);
	}

	/** Shared ownership and filesystem preflight; this method never mutates. */
	private function preflightAdoption(array $map, bool $resume) : array
	{
		$manifest = $this->namespace.'/.identity.json';
		$pending = $this->namespace.'/.pending';
		if ((!$resume && (\file_exists($manifest) || \is_link($manifest)))
			|| ($resume && (!\is_file($pending) || \is_link($pending)))) {
			$this->fail();
		}
		$roots = $this->legacyRoots();
		$state = ['version' => 2, 'owners' => []];
		$seen = [];
		foreach ($map['accounts'] as $entry) {
			$identity = $entry['identity'] ?? '';
			$id = self::Identity($identity);
			$source = $entry['source'] ?? '';
			$this->relative($source, 2);
			if (!isset($roots[$source]) || isset($state['owners'][$id]) || isset($seen[$source])) {
				$this->fail();
			}
			$stat = $roots[$source];
			$physical = $stat['dev'].':'.$stat['ino'];
			if (isset($seen[$physical])) {
				$this->fail();
			}
			$seen[$source] = $seen[$physical] = true;
			$parent = $this->directory($this->base.'/'.\dirname($source));
			$owner = ['identity' => $identity, 'legacy' => $source, 'dev' => $stat['dev'], 'ino' => $stat['ino'],
				'parent' => ['dev' => $parent['dev'], 'ino' => $parent['ino']], 'children' => []];
			$children = [];
			foreach (($entry['children'] ?? []) as $child) {
				$childId = self::Identity($identity, $child['identity'] ?? '');
				$name = $child['source'] ?? '';
				$this->relative($name, 1);
				if ('' === ($child['identity'] ?? '') || isset($children[$name]) || isset($owner['children'][$childId])
					|| '.' === $name[0] || \in_array($name, self::MAIN_DIRS, true)) {
					$this->fail();
				}
				$childStat = $this->directory($this->base.'/'.$source.'/'.$name);
				$childPhysical = $childStat['dev'].':'.$childStat['ino'];
				if (isset($seen[$childPhysical])) {
					$this->fail();
				}
				$seen[$childPhysical] = true;
				$children[$name] = true;
				$owner['children'][$childId] = ['identity' => $child['identity'], 'legacy' => $name,
					'dev' => $childStat['dev'], 'ino' => $childStat['ino']];
			}
			$path = $this->base.'/'.$source;
			foreach ($this->names($path) as $name) {
				$item = $this->stat($path.'/'.$name, $stat['dev']);
				if ('sign_me' === $name || '.accounts-v2' === $name
					|| (0040000 === ($item['mode'] & 0170000) && !isset($children[$name]) && !\in_array($name, self::MAIN_DIRS, true))) {
					$this->fail();
				}
			}
			$this->inventory($path, $stat['dev']);
			$state['owners'][$id] = $owner;
		}
		if (\count($map['accounts']) !== \count($roots)) {
			$this->fail();
		}

		$namespaceExists = \file_exists($this->namespace) || \is_link($this->namespace);
		$temps = [];
		if ($namespaceExists) {
			$namespaceStat = $this->directory($this->namespace);
			if (!$this->privatePermissions($this->namespace, $namespaceStat)) {
				$this->fail();
			}
			$lock = $this->namespace.'/.identity.lock';
			if (\file_exists($lock) || \is_link($lock)) {
				$lockStat = $this->stat($lock);
				if (0100000 !== ($lockStat['mode'] & 0170000)) {
					$this->fail();
				}
			}
			$temps = $this->metadataTemps($resume || !$state['owners'], []);
		} else if ($resume) {
			$this->fail();
		}

		if ($resume) {
			$this->checkPending($pending);
			if (\file_exists($manifest) || \is_link($manifest)) {
				$this->stat($manifest);
				if (\json_decode(\file_get_contents($manifest), true, 512, JSON_THROW_ON_ERROR) !== $state) {
					$this->fail();
				}
			}
		} else if (\file_exists($pending) || \is_link($pending)) {
			$this->fail();
		}
		return [$state, $temps];
	}

	private function inventory(string $path, int $device) : void
	{
		foreach ($this->names($path) as $name) {
			$item = $path.'/'.$name;
			$stat = $this->stat($item, $device);
			if (0040000 === ($stat['mode'] & 0170000)) {
				$this->inventory($item, $device);
			}
		}
	}

	/**
	 * Lists what the registry contains. The operator compares it with own
	 * records first: unchanged, the other operations do not accept it.
	 */
	public function DraftMap() : array
	{
		if ('cli' !== PHP_SAPI) {
			$this->fail();
		}
		[$json] = $this->readPrivateControlFile($this->namespace.'/.identity.json', self::MAX_REGISTRY_BYTES);
		self::decodeJsonStrict($json, self::MAX_REGISTRY_BYTES);
		$state = \json_decode($json, true, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
		if (2 !== ($state['version'] ?? null) || !\is_array($state['owners'] ?? null)) {
			$this->fail('The registry has an unknown format');
		}
		$entry = static fn(string $id, array $receipt) : array => ['identity' => $receipt['identity'],
			'layout' => isset($receipt['legacy']) ? 'legacy' : 'v2', 'source' => $receipt['legacy'] ?? $id];
		$accounts = [];
		foreach ($state['owners'] as $id => $owner) {
			$children = [];
			foreach ($owner['children'] ?? [] as $childId => $child) {
				$children[] = $entry($childId, $child);
			}
			$accounts[] = $entry($id, $owner) + ($children ? ['children' => $children] : []);
		}
		return ['authoritative_ownership' => false, 'accounts' => $accounts];
	}

	/** Re-attest only existing identity/path bindings after an offline restore. */
	public function Reattest(array $map, bool $resume = false) : void
	{
		if ('cli' !== PHP_SAPI || !\function_exists('fsync') || true !== ($map['authoritative_ownership'] ?? null)
			|| !\is_array($map['accounts'] ?? null)) {
			$this->fail('The map needs "authoritative_ownership": true and a list "accounts"');
		}
		$this->assertRuntimeAuthority();
		if (null !== $this->acceptanceAuthority) {
			$this->fail();
		}
		$this->locked(function () use ($map, $resume) {
			$this->syncDirectory();
			$manifest = $this->namespace.'/.identity.json';
			$stat = $this->stat($manifest);
			if (!$this->privatePermissions($manifest, $stat) || $stat['size'] > self::MAX_REGISTRY_BYTES) {
				$this->fail();
			}
			[$registryJson, $readStat] = $this->readPrivateControlFile($manifest, self::MAX_REGISTRY_BYTES);
			if (!self::sameFileStat($stat, $readStat)) {
				$this->fail();
			}
			self::decodeJsonStrict($registryJson, self::MAX_REGISTRY_BYTES);
			$state = \json_decode($registryJson, true, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
			if (2 !== ($state['version'] ?? null) || !\is_array($state['owners'] ?? null)
				|| \count($map['accounts']) !== \count($state['owners'])) {
				$this->fail('The map names '.\count($map['accounts']).' main accounts, the registry has '.\count((array) ($state['owners'] ?? [])));
			}
			$seen = $physical = $legacy = $fresh = [];
			foreach ($map['accounts'] as $index => $entry) {
				$number = 'Main account '.((int) $index + 1).' of the map';
				$id = self::Identity($entry['identity'] ?? '');
				$owner = $state['owners'][$id] ?? null;
				if (null === $owner || isset($seen[$id]) || !empty($owner['deleting'])
					|| ($owner['identity'] ?? null) !== $entry['identity']) {
					$this->fail($number.' is not in the registry, is named twice or was being deleted');
				}
				$seen[$id] = true;
				$isLegacy = isset($owner['legacy']);
				if (($entry['layout'] ?? 'legacy') !== ($isLegacy ? 'legacy' : 'v2')
					|| ($entry['source'] ?? null) !== ($isLegacy ? $owner['legacy'] : $id)) {
					$this->fail($number.' has another "layout" or "source" than the registry');
				}
				if ($isLegacy) {
					$this->relative($owner['legacy'], 2);
					$legacy[] = $owner['legacy'];
					$parent = $this->directory($this->base.'/'.\dirname($owner['legacy']));
					$owner['parent'] = ['dev' => $parent['dev'], 'ino' => $parent['ino']];
				} else {
					$fresh[] = $id;
				}
				$path = $this->path($owner);
				$this->refreshReceipt($path, $owner, $physical);
				if (!\is_array($entry['children'] ?? []) || !\is_array($owner['children'] ?? null)
					|| \count($entry['children'] ?? []) !== \count($owner['children'])) {
					$this->fail($number.' has '.\count((array) ($entry['children'] ?? [])).' additional accounts, in the registry it has '
						.\count((array) ($owner['children'] ?? [])));
				}
				$children = [];
				foreach (($entry['children'] ?? []) as $childEntry) {
					$childId = self::Identity($owner['identity'], $childEntry['identity'] ?? '');
					$child = $owner['children'][$childId] ?? null;
					if (null === $child || isset($children[$childId]) || '' === $child['identity']) {
						$this->fail($number.' has an additional account that is not in the registry or is named twice');
					}
					$children[$childId] = true;
					$isLegacyChild = isset($child['legacy']);
					if (($childEntry['layout'] ?? 'legacy') !== ($isLegacyChild ? 'legacy' : 'v2')
						|| ($childEntry['source'] ?? null) !== ($isLegacyChild ? $child['legacy'] : $childId)) {
						$this->fail($number.' has an additional account with another "layout" or "source" than the registry');
					}
					if ($isLegacyChild) {
						$this->relative($child['legacy'], 1);
					} else {
						$this->directory($path.'/.accounts-v2');
					}
					$this->refreshReceipt($this->childPath($owner, $child), $child, $physical);
					$owner['children'][$childId] = $child;
				}
				$this->validateOwner($owner);
				$this->inventory($path, $owner['dev']);
				$state['owners'][$id] = $owner;
			}
			$actualLegacy = \array_keys($this->legacyRoots());
			$temps = $this->metadataTemps(true, $fresh);
			\sort($legacy); \sort($actualLegacy);
			if ($legacy !== $actualLegacy) {
				$this->fail();
			}
			$pending = $this->namespace.'/.pending';
			if ($resume) {
				$this->checkPending($pending);
			} else {
				$handle = @\fopen($pending, 'xb');
				if (!$handle && \file_exists($pending)) {
					$this->fail('An earlier run was interrupted. Find out why, then use --resume with the same map');
				}
				if (!$handle || !\chmod($pending, 0600) || !\fflush($handle) || !\fsync($handle)) {
					$handle && \fclose($handle);
					$this->fail();
				}
				\fclose($handle);
			}
			$this->syncDirectory();
			$this->removeTemps($temps);
			$this->save($state, true);
			if (!\unlink($pending)) {
				$this->fail();
			}
			$this->syncDirectory();
		}, true);
	}

	private function refreshReceipt(string $path, array &$receipt, array &$seen) : void
	{
		$stat = $this->directory($path);
		$key = $stat['dev'].':'.$stat['ino'];
		if (isset($seen[$key])) {
			$this->fail('Two accounts have the same directory');
		}
		$seen[$key] = true;
		$receipt['dev'] = $stat['dev'];
		$receipt['ino'] = $stat['ino'];
	}

	private function checkPending(string $path) : void
	{
		$stat = $this->stat($path);
		if (0100000 !== ($stat['mode'] & 0170000) || !$this->privatePermissions($path, $stat) || 0 !== $stat['size']) {
			$this->fail();
		}
	}

	/** Only private generated registry scratch files may be retired offline. */
	private function metadataTemps(bool $allow, array $fresh) : array
	{
		$temps = $actualFresh = [];
		foreach ($this->names($this->namespace) as $name) {
			if (\in_array($name, ['.identity.lock', '.identity.json', '.pending'], true)) {
				continue;
			}
			if (\preg_match('/^\.identity-[a-f0-9]{24}$/D', $name)) {
				$path = $this->namespace.'/'.$name;
				$stat = $this->stat($path, $this->directory($this->namespace)['dev']);
				if (!$allow || 0100000 !== ($stat['mode'] & 0170000) || !$this->privatePermissions($path, $stat)
					|| $stat['size'] > self::MAX_REGISTRY_BYTES) {
					$this->fail();
				}
				$temps[$name] = [$stat['dev'], $stat['ino']];
			} else {
				$actualFresh[] = $name;
			}
		}
		\sort($fresh); \sort($actualFresh);
		if ($fresh !== $actualFresh) {
			$this->fail('The account directories differ from the registry, missing: '
				.(\implode(', ', \array_diff($fresh, $actualFresh)) ?: 'none').', unknown: '
				.(\preg_replace('#[^/ ,]*@[^/ ,]*#', '(address)', \implode(', ', \array_diff($actualFresh, $fresh))) ?: 'none'));
		}
		return $temps;
	}

	private function removeTemps(array $temps, bool $durable = true) : void
	{
		foreach ($temps as $name => $receipt) {
			$path = $this->namespace.'/'.$name;
			$stat = $this->stat($path);
			if ([$stat['dev'], $stat['ino']] !== $receipt || !@\unlink($path)) {
				$this->fail();
			}
		}
		if ($durable) {
			$this->syncDirectory();
		}
	}

	private function hasNames(string $path) : bool
	{
		$hasNames = false;
		foreach ($this->names($path) as $_name) {
			$hasNames = true;
		}
		return $hasNames;
	}

	private function allocation(string $parent, string $target) : array
	{
		$stat = $this->directory($parent);
		return ['target' => $target, 'parent' => ['dev' => $stat['dev'], 'ino' => $stat['ino']]];
	}

	private function checkAllocation(string $parent, string $target, array $record) : void
	{
		$intent = $record['allocating'];
		if (($intent['target'] ?? null) !== $target || isset($record['dev']) || isset($record['ino'])) {
			$this->fail();
		}
		$this->checkReceipt($parent, $intent['parent'] ?? []);
		$path = $parent.'/'.$target;
		if (\file_exists($path) || \is_link($path)) {
			$stat = $this->directory($path);
			$parentStat = $this->directory($parent);
			if ($stat['dev'] !== $parentStat['dev'] || $stat['uid'] !== $parentStat['uid']
				|| !$this->privatePermissions($path, $stat) || $this->hasNames($path)) {
				$this->fail();
			}
		}
	}

	private function finishAllocation(string $parent, string $target, array &$record) : void
	{
		$this->checkAllocation($parent, $target, $record);
		$this->mkdir($parent.'/'.$target);
		$stat = $this->directory($parent.'/'.$target);
		if (\function_exists('fsync')) {
			$this->syncDirectory($parent);
		}
		unset($record['allocating']);
		$record['dev'] = $stat['dev'];
		$record['ino'] = $stat['ino'];
	}
}
