<?php

namespace RainLoop\Providers\AddressBook;

use SnappyMail\DAV\Uri;
use SnappyMail\DAV\UriException;

/** Access only under the account sync lock. Never store credentials or contact contents. */
final class DavBinding
{
	private string $file;
	private array $state = [];

	public function __construct(string $file)
	{
		$this->file = $file;
		\clearstatcache(true, $file);
		if (\file_exists($file)) {
			$data = \json_decode(\file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
			if (!isset($data['book'], $data['generation'], $data['local'])
				|| !\is_array($data['local']) || !\is_string($data['book']) || !\is_string($data['generation'])) {
				throw new \UnexpectedValueException('Invalid CardDAV binding');
			}
			$this->state = $data;
		}
	}

	/**
	 * Decode octets that may stand literally in a path segment: servers list the
	 * same collection either way (Radicale writes "@" as %40). Never turn encoded
	 * delimiters into path separators.
	 */
	public static function canonical(string $url) : string
	{
		$uri = Uri::parse($url);
		if (null !== $uri['query'] || \preg_match('/%(?![0-9a-f]{2})/i', $uri['path'])) {
			throw new UriException('Invalid CardDAV collection or member URI');
		}
		$path = \preg_replace_callback('/%[0-9a-f]{2}/i', static function ($match) {
			$byte = \rawurldecode($match[0]);
			return \preg_match('/^[a-zA-Z0-9._~!$&\'()*+,;=:@-]$/D', $byte) ? $byte : \strtoupper($match[0]);
		}, $uri['path']);
		if (\preg_match('~/(?:\.|\.\.)(?:/|$)~', $path)) {
			throw new UriException('Ambiguous DAV path');
		}
		return $uri['origin'] . $path;
	}

	public static function member(string $collection, string $href) : bool
	{
		$url = self::canonical($href);
		$parent = \substr($url, 0, \strrpos($url, '/') + 1);
		return $parent === self::canonical($collection) && !\preg_match('~(?:%2F|%5C|%25)~i', \substr($url, \strlen($parent)));
	}

	/** Whether the collection is the one the user entered, and not one that was found on the server */
	public static function isAddress(string $collection, string $url) : bool
	{
		$endpoint = DavOriginPolicy::endpoint($url);
		return self::canonical($collection) === self::canonical($endpoint['origin'] . \rtrim($endpoint['path'], '/') . '/');
	}

	/** Before first discovery, only a direct match can receive newly created contacts. */
	public function reserve(string $url, string $user) : void
	{
		if (!$this->state || !empty($this->state['initial'])) {
			$endpoint = DavOriginPolicy::endpoint($url);
			$direct = $endpoint['origin'] . \rtrim($endpoint['path'], '/') . '/';
			$this->save(\hash('sha256', self::canonical($direct) . "\0" . $user), [], true);
		}
	}

	public function isolated() : array
	{
		return $this->state['local'] ?? [];
	}

	/** True permits normal sync. A confirmed switch changes metadata only, never contacts. */
	public function check(string $url, string $user, array $rows, array $remote, string $confirmation, array &$notice,
		bool $entered = true) : bool
	{
		$book = \hash('sha256', self::canonical($url) . "\0" . $user);
		$known = [];
		$ids = [];
		foreach ($rows as $row) {
			$id = $row['id_contact'];
			$ids[$id] = true;
			if (!isset($this->state['local'][$id]) && '' !== $row['etag']) {
				$known[$row['id_contact_str']] = $row['etag'];
			}
		}
		// An orphaned pending edit can have an empty ETag. Only a known-empty
		// setup may implicitly export new contacts before the first listing.
		$initial = !empty($this->state['initial']);
		$changed = $this->state ? $book !== $this->state['book'] : (bool) $rows;
		if ($initial) {
			$changed = $rows && ($changed || $known || \in_array(1, \array_column($rows, 'deleted')));
		}
		// Another address book than the entered one can belong to someone else: ask before the first link
		$changed = $changed || (!$entered && (!$this->state || $initial));
		$tags = [];
		foreach ($remote as $key => $item) {
			$tags[$key] = $item['etag'];
		}
		// With partial overlap, simultaneous losses and additions without even one
		// unchanged version are ambiguous. A single genuine deletion still works.
		$replaced = $known && $tags && (!\array_intersect_key($known, $tags)
			|| (\array_diff_key($known, $tags) && \array_diff_key($tags, $known)
				&& !\array_intersect_assoc($known, $tags)));
		if ($changed || $replaced) {
			\ksort($tags);
			\ksort($ids);
			$challenge = \hash('sha256', \serialize([$this->file, $this->state, $book, $tags, $ids]));
			if (!\hash_equals($challenge, $confirmation)) {
				$notice['blocked'] = true;
				$notice['challenge'] = $challenge;
				$notice['target'] = self::canonical($url);
				$notice['user'] = $user;
				return false;
			}
			$this->save($book, $ids);
			$notice['rebound'] = true;
			return false;
		}
		if ('' !== $confirmation) {
			return false; // stale or replayed confirmation must never initiate a normal sync
		}
		if (!$this->state || $initial) {
			$this->save($book, []);
		}
		return true;
	}

	public function hasHistory(array $rows) : bool
	{
		foreach ($rows as $row) {
			if (!isset($this->state['local'][$row['id_contact']]) && '' !== $row['etag']) {
				return true;
			}
		}
		return false;
	}

	/** Whether a local addition, edit or deletion is waiting for the server */
	public function hasUnsent(array $rows) : bool
	{
		foreach ($rows as $row) {
			if (!isset($this->state['local'][$row['id_contact']]) && (empty($row['deleted'])
				? '' === $row['etag'] || !empty($row['pending'])
				: '' !== $row['etag'])) {
				return true;
			}
		}
		return false;
	}

	private function save(string $book, array $local, bool $initial = false) : void
	{
		$data = \json_encode(['book' => $book, 'initial' => $initial, 'generation' => \bin2hex(\random_bytes(16)),
			'local' => $local], JSON_THROW_ON_ERROR);
		$tmp = $this->file . '.tmp';
		if (\file_put_contents($tmp, $data) !== \strlen($data) || !\rename($tmp, $this->file)) {
			throw new \RuntimeException('Cannot persist CardDAV binding');
		}
	}
}
