<?php

namespace SnappyMail\SMime;

use SnappyMail\File\Temporary;

/**
 * PHP 8.3.0 PKCS7_NOOLDMIMETYPE
 */

class OpenSSL
{
	private string $homedir;
	private string $certificateDirectory;
	private array $headers = [];
	private int $flags = 0;
	private int $cipher_algo = \OPENSSL_CIPHER_AES_128_CBC; // \OPENSSL_CIPHER_AES_256_CBC
	private ?string $untrusted_certificates_filename = null;

	// Used for sign and decrypt
	private $certificate; // OpenSSLCertificate|array|string
	private $privateKey; // OpenSSLAsymmetricKey|OpenSSLCertificate|array|string

	function __construct(string $homedir)
	{
		$this->homedir = $homedir;
		// The legacy root mixed message discovery and explicit imports. It has
		// no trustworthy provenance and must never be promoted implicitly.
		$this->certificateDirectory = $homedir.'/explicit-v1';
	}

	public function getCertificate(string $filename) : string
	{
		if (!\preg_match('/^[a-f0-9]{64}\.crt$/D', $filename)) {
			throw new \RuntimeException('S/MIME recipient certificate unavailable');
		}
		$certificate = @\file_get_contents($this->certificateDirectory.'/'.$filename);
		if (false === $certificate || \openssl_x509_fingerprint($certificate, 'sha256').'.crt' !== $filename) {
			throw new \RuntimeException('S/MIME recipient certificate unavailable');
		}
		return $certificate;
	}

	public function storeCertificate(string $certificate) : bool
	{
		$certificate = self::pemData($certificate);
		if (null === $certificate) {
			return false;
		}
		$parsed = \openssl_x509_read($certificate);
		$pem = '';
		$key = $parsed ? \openssl_x509_fingerprint($parsed, 'sha256') : false;
		if (!$key || !\openssl_x509_export($parsed, $pem)) {
			\SnappyMail\Log::error('OpenSSL', "parse: " . \openssl_error_string());
			return false;
		}
		\RainLoop\Utils::saveFile($this->certificateDirectory.'/'.$key.'.crt', $pem);
		$this->certificates(true);
		\SnappyMail\Log::debug('OpenSSL', "certificate {$key} explicitly imported");
		return true;
	}

	public function certificates(bool $force = false) : array
	{
		if (!\is_dir($this->certificateDirectory)) {
			return [];
		}
		$cacheFile = $this->certificateDirectory.'/certificates.json';
		$result = (!$force && \file_exists($cacheFile))
			? \json_decode(\file_get_contents($cacheFile), true)
			: null;
		// Older versions only knew the address of the subject
		if (\is_array($result) && \in_array(null, \array_column($result, 'emailAddress'), true)) {
			$result = null;
		}
		if (!\is_array($result)) {
			$keys = [];
			foreach (\glob("{$this->homedir}/*.key") as $file) {
				$data = \file_get_contents($file);
				// Can't check ENCRYPTED PRIVATE KEY
				if (\str_contains($data, '-----BEGIN PRIVATE KEY-----')) {
					$keys[] = [\basename($file), $data];
				}
			}
			$result = [];
			foreach (\glob($this->certificateDirectory.'/*.crt') as $file) {
				$filename = \basename($file);
				$certificate = \file_get_contents($file);
				$data = \openssl_x509_parse($certificate);
				if ($data) {
					$key = \openssl_x509_fingerprint($certificate, 'sha256');
					if ($key.'.crt' !== $filename) {
						continue;
					}
					// Certificates of public authorities have the address only in the extension
					\preg_match_all('/(?:^|,\s*)email:([^,\s]+)/', $data['extensions']['subjectAltName'] ?? '', $matches);
					$emails = \array_values(\array_unique(\array_map('strtolower', \array_merge(
						(array) ($data['subject']['emailAddress'] ?? []),
						$matches[1]
					))));
					$name = (array) ($data['subject']['CN'] ?? $emails);
//					Use $data['extensions']['authorityKeyIdentifier'] to bundle parent certificate
					$short = [
						'file' => $filename,
						'id' => $key,
						'CN' => $name[0] ?? '',
						'emailAddress' => $emails[0] ?? '',
						'emails' => $emails,
//						'validTo' => \gmdate('Y-m-d\\TH:i:s\\Z', $data['validTo_time_t']),
						'validTo_time_t' => $data['validTo_time_t'],
						'smimesign' => false,
						'smimeencrypt' => false,
						'privateKey' => null // not found or encrypted
					];
					foreach ($data['purposes'] as $purpose) {
						if ('smimesign' === $purpose[2] || 'smimeencrypt' === $purpose[2]) {
							// [general availability, tested purpose]
							$short[$purpose[2]] = $purpose[0] || $purpose[1];
						}
					}
					foreach ($keys as $key) {
						if (\openssl_x509_check_private_key($certificate, $key[1])) {
							$short['privateKey'] = $key[0];
							break;
						}
					}
					$result[] = $short;
				} else {
					\SnappyMail\Log::error('OpenSSL', "parse({$file}): " . \openssl_error_string());
				}
			}
			\RainLoop\Utils::saveFile($cacheFile, \json_encode($result));
		}

		return $result;
	}

	public function privateKeys() : array
	{
//		\glob("{$this->homedir}/*.key");
	}

	public static function isSupported() : bool
	{
		return \defined('PKCS7_DETACHED');
	}

	// Request-facing loaders accept material in memory, never a filename/stream
	// locator. Strip optional export metadata so only PEM reaches OpenSSL, which
	// remains responsible for the actual material and passphrase.
	public static function pemData($value) : ?string
	{
		if (!\is_string($value)
			|| !\preg_match('/-----BEGIN ([A-Z0-9 -]+)-----\R/', $value, $match, \PREG_OFFSET_CAPTURE)) {
			return null;
		}
		$pem = \substr($value, $match[0][1]);
		return \str_contains($pem, '-----END '.$match[1][0].'-----') ? $pem : null;
	}

	public function setCertificate(/*OpenSSLCertificate|string*/$certificate)
	{
		$this->certificate = null;
		if (!($certificate instanceof \OpenSSLCertificate) && !\is_resource($certificate)
			&& null === ($certificate = self::pemData($certificate))) {
			throw new \RuntimeException('S/MIME certificate must contain PEM data');
		}
		$this->certificate = \openssl_x509_read($certificate);
		if (!$this->certificate) {
			throw new \RuntimeException('OpenSSL x509: ' . \openssl_error_string());
		}
		if ($this->privateKey && !\openssl_x509_check_private_key($this->certificate, $this->privateKey)) {
			throw new \RuntimeException('OpenSSL x509: ' . \openssl_error_string());
		}
	}

	public function setPrivateKey(/*OpenSSLAsymmetricKey|string*/$privateKey,
		?\SnappyMail\SensitiveString $passphrase = null
	) : void
	{
		$this->privateKey = null;
		if (!($privateKey instanceof \OpenSSLAsymmetricKey) && !\is_resource($privateKey)
			&& null === ($privateKey = self::pemData($privateKey))) {
			throw new \RuntimeException('S/MIME private key must contain PEM data');
		}
		$this->privateKey = \openssl_pkey_get_private($privateKey, $passphrase);
		if (!$this->privateKey) {
			throw new \RuntimeException('OpenSSL setPrivateKey: ' . \openssl_error_string());
		}
		if ($this->certificate && !\openssl_x509_check_private_key($this->certificate, $this->privateKey)) {
			throw new \RuntimeException('OpenSSL setPrivateKey: ' . \openssl_error_string());
		}
	}

	public function exportPrivateKey(?\SnappyMail\SensitiveString $passphrase = null): string
	{
		if (!$this->privateKey) {
			throw new \RuntimeException('OpenSSL exportPrivateKey: key not loaded');
		}
		$options = [
			'config' => __DIR__ . '/openssl.cnf',
			'encrypt_key' => true,
			'encrypt_key_cipher' => \OPENSSL_CIPHER_AES_256_CBC
		];
		$output = '';
		if (!\openssl_pkey_export($this->privateKey, $output, $passphrase, $options)) {
			throw new \RuntimeException('OpenSSL exportPrivateKey: ' . \openssl_error_string());
		}
		return $output;
	}

/*
	public function asn1parse(/*string|Temporary* / $input) : ?string
	{
		if (\is_string($input)) {
			$tmp = new Temporary('smimein-');
			if (!$tmp->putContents($input)) {
				return null;
			}
			$input = $tmp;
		}
		`openssl asn1parse -in $input->filename()`
	}
*/
	public function decrypt(/*string|Temporary*/ $input) : ?string
	{
		if (\is_string($input)) {
			$tmp = new Temporary('smimein-');
			if (!$tmp->putContents($input)) {
				return null;
			}
			$input = $tmp;
		}
		$output = new Temporary('smimeout-');
		if (!\openssl_pkcs7_decrypt(
			$input->filename(),
			$output->filename(),
			$this->certificate,
			$this->privateKey
		)) {
			throw new \RuntimeException('OpenSSL decrypt: ' . \openssl_error_string());
		}
		return $output->getContents();
	}

	public function encrypt(/*string|Temporary*/$input, array $certificates) : ?string
	{
		foreach ($certificates as $index => $certificate) {
			if (!($certificate instanceof \OpenSSLCertificate) && !\is_resource($certificate)) {
				$certificates[$index] = self::pemData($certificate);
				if (null === $certificates[$index]) {
					throw new \RuntimeException('S/MIME recipient certificate must contain PEM data');
				}
			}
		}
		if (\is_string($input)) {
			$tmp = new Temporary('smimein-');
			if (!$tmp->putContents($input)) {
				return null;
			}
			$input = $tmp;
		}
		$output = new Temporary('smimeout-');
		$flags = \defined('PKCS7_NOOLDMIMETYPE') ? \PKCS7_NOOLDMIMETYPE : 0;
		if (!\openssl_pkcs7_encrypt(
			$input->filename(),
			$output->filename(),
			$certificates,
			$this->headers,
			$flags,
			$this->cipher_algo
		)) {
			throw new \RuntimeException('OpenSSL encrypt: ' . \openssl_error_string());
		}

		/**
		 * Only fetch the body part
		 */
		$fp = $output->fopen();
		// Skip headers
		while (\trim(\fgets($fp)));
		// Fetch the body
		$encrypted = '';
		do {
			$line = \fgets($fp);
			if (!\trim($line)) {
				return $encrypted;
			}
			$encrypted .= $line;
		} while (true);

		return $data;
	}

	public function sign(/*string|Temporary*/$input, bool $detached = true)
	{
		if (\is_string($input)) {
			$tmp = new Temporary('smimein-');
			if (!$tmp->putContents($input)) {
				return null;
			}
			$input = $tmp;
		}
		$output = new Temporary('smimeout-');
		if (!\openssl_pkcs7_sign(
			$input->filename(),
			$output->filename(),
			$this->certificate,
			$this->privateKey,
			$this->headers,
			$detached ? \PKCS7_DETACHED | \PKCS7_BINARY : 0, // | PKCS7_NOCERTS | PKCS7_NOATTR
			$this->untrusted_certificates_filename
		)) {
			throw new \RuntimeException('OpenSSL sign: ' . \openssl_error_string());
		}

		/**
		 * Only fetch the signed body part
		 */
		$fp = $output->fopen();
		$micalg = '';
		while (!\feof($fp)) {
			$line = \fgets($fp);
			$fp = $output->fopen();
			while (!\feof($fp)) {
				$line = \fgets($fp);
/*
				if (!$micalg && \str_contains($line, 'Content-Type: multipart/signed')) {
					\preg_match('/micalg="([^"+])"/', $line, $match);
					$micalg = $match[1];
				}
*/
				if (($detached && \str_contains($line, 'Content-Type: application/x-pkcs7-signature'))
				 || (!$detached && \str_contains($line, 'Content-Type: application/x-pkcs7-mime'))
				) {
					// Skip headers
					while (\trim(\fgets($fp)));
					// Fetch the body
					$signature = '';
					do {
						$line = \fgets($fp);
						if (!\trim($line)) {
							return $signature;
						}
						$signature .= $line;
					} while (true);
				}
			}
		}

		throw new \RuntimeException('OpenSSL sign: failed to find p7s');
	}

	/**
	 * $opaque = true, when the message is not detached
	 */
	public function verify(/*string|Temporary*/$input, ?string $signers_certificates_filename = null, bool $opaque = false)
	{
		if (\is_string($input)) {
			$tmp = new Temporary('smimein-');
			if (!$tmp->putContents($input)) {
				return null;
			}
			$opaque |= \str_contains($input, 'application/pkcs7-mime') || \str_contains($input, 'application/x-pkcs7-mime');
			$input = $tmp;
		}
		$output = $opaque ? new Temporary('smimeout-') : null;
		if (true !== \openssl_pkcs7_verify(
			$input->filename(),
			// Skip signer certificate-chain validation while still checking signatures.
			\PKCS7_NOVERIFY,
			$signers_certificates_filename ?: null,
			$ca_info = [],
			$this->untrusted_certificates_filename,
			$output ? $output->filename() : null,
			$output_filename = null
		)) {
			throw new \RuntimeException('OpenSSL verify: ' . \openssl_error_string());
		}
		return [
			'body' => $output ? $output->getContents() : null,
			'success' => true
		];
	}
}
