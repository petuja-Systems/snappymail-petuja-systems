<?php

/*
 * This file is part of MailSo.
 *
 * (c) 2014 Usenko Timur
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace MailSo\Cache\Drivers;

/**
 * @category MailSo
 * @package Cache
 * @subpackage Drivers
 */
class File implements \MailSo\Cache\DriverInterface
{
	private string $sCacheFolder;

	private string $sKeyPrefix = '';

	function __construct(string $sCacheFolder)
	{
		$this->sCacheFolder = \rtrim(\trim($sCacheFolder), '\\/').'/';
		\MailSo\Base\Utils::mkdir($this->sCacheFolder);

		// http://www.brynosaurus.com/cachedir/
		$tag = $this->sCacheFolder . 'CACHEDIR.TAG';
		\is_file($tag) || \file_put_contents($tag, 'Signature: 8a477f597d28d172789f06886806bc55');
	}

	public function setPrefix(string $sKeyPrefix) : void
	{
		$this->sKeyPrefix = '';
		if (!empty($sKeyPrefix)) {
			$sKeyPrefix = \hash('sha256', "petuja.email/account-cache/v2\0".$sKeyPrefix);
			$this->sKeyPrefix = '__/'.
				\substr($sKeyPrefix, 0, 2).'/'.\substr($sKeyPrefix, 2, 2).'/'.
				$sKeyPrefix.'/';
		}
	}

	public function Set(string $sKey, string $sValue) : bool
	{
		$sPath = $this->generateCachedFileName($sKey, true);
		return '' !== $sPath && \MailSo\Base\Utils::writeFile($sPath, $sValue, false);
	}

	public function Exists(string $sKey) : bool
	{
		$sPath = $this->generateCachedFileName($sKey);
		return '' !== $sPath && \file_exists($sPath);
	}

	public function Get(string $sKey) : ?string
	{
		$sValue = null;
		$sPath = $this->generateCachedFileName($sKey);
		if ('' !== $sPath && \file_exists($sPath)) {
			$sValue = \file_get_contents($sPath);
		}
		return \is_string($sValue) ? $sValue : null;
	}

	public function Delete(string $sKey) : void
	{
		$sPath = $this->generateCachedFileName($sKey);
		if ('' !== $sPath && \file_exists($sPath)) {
			\unlink($sPath);
		}
	}

	public function GC(int $iTimeToClearInHours = 24) : bool
	{
		\MailSo\Base\Utils::RecTimeDirRemove($this->sCacheFolder, 3600 * $iTimeToClearInHours);
		return true;
	}

	private function generateCachedFileName(string $sKey, bool $bMkDir = false) : string
	{
		$sFilePath = '';
		if (3 < \strlen($sKey)) {
			$sKeyPath = \sha1($sKey);
			$sFilePath = $this->sCacheFolder . $this->sKeyPrefix
				. \substr($sKeyPath, 0, 2) . '/' . \substr($sKeyPath, 2, 2) . '/' . $sKeyPath;
			if ($bMkDir) {
				$dir = \dirname($sFilePath);
				try {
					\MailSo\Base\Utils::mkdir($dir);
				} catch (\RuntimeException $oException) {
					\error_log($oException->getMessage());
					$sFilePath = '';
				}
			}
		}
		return $sFilePath;
	}
}
