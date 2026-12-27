<?php

/*
 * This file is part of MailSo.
 *
 * (c) 2014 Usenko Timur
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace MailSo\Mime;

/**
 * @category MailSo
 * @package Mime
 */
class EmailCollection extends \MailSo\Base\Collection
{
	/**
	 * @param string $sCharset Of names in a received header that are neither UTF-8 nor encoded
	 */
	function __construct($mEmailAddresses = '', string $sCharset = '')
	{
		if (\is_string($mEmailAddresses)) {
			parent::__construct();
			$this->parseEmailAddresses($mEmailAddresses, $sCharset);
		} else {
			parent::__construct($mEmailAddresses);
		}
	}

	public function append($oEmail, bool $bToTop = false) : void
	{
		assert($oEmail instanceof Email);
		parent::append($oEmail, $bToTop);
	}

	public function Unique() : self
	{
		$aReturn = array();

		foreach ($this as $oEmail) {
			$sEmail = $oEmail->GetEmail();
			if (!isset($aReturn[$sEmail])) {
				$aReturn[$sEmail] = $oEmail;
			}
		}

		return new static($aReturn);
	}

	public function ToString(bool $bConvertSpecialsName = false, bool $bIdn = false) : string
	{
		$aReturn = array();
		foreach ($this as $oEmail) {
			$aReturn[] = $oEmail->ToString($bConvertSpecialsName, $bIdn);
		}

		return \implode(', ', $aReturn);
	}

	public function __toString() : string
	{
		return $this->ToString();
	}

	private function parseEmailAddresses(string $sRawEmails, string $sCharset) : void
	{
//		$sRawEmails = \MailSo\Base\Utils::Trim($sRawEmails);
		$sRawEmails = \trim($sRawEmails);

		$sWorkingRecipientsLen = \strlen($sRawEmails);
		if (!$sWorkingRecipientsLen) {
			return;
		}

		$iEmailStartPos = 0;
		$bFirst = true;
		$aCache = array();

		for ($iCurrentPos = 0; $iCurrentPos <= $sWorkingRecipientsLen; ++$iCurrentPos) {
			if ($iCurrentPos < $sWorkingRecipientsLen && !\in_array($sRawEmails[$iCurrentPos], [',', ';'])) {
				$bSpace = \ctype_space($sRawEmails[$iCurrentPos]);
				$iCurrentPos = Email::tokenEnd($sRawEmails, $iCurrentPos, $bFirst, $aCache) ?? $iCurrentPos;
				$bFirst = $bFirst && $bSpace;
				continue;
			}

			try
			{
				$this->append(
					Email::Parse(\substr($sRawEmails, $iEmailStartPos, $iCurrentPos - $iEmailStartPos), $sCharset)
				);
			}
			catch (\Throwable $oException) {}

			$iEmailStartPos = $iCurrentPos + 1;
			$bFirst = true;
		}
	}

	#[\ReturnTypeWillChange]
	public function jsonSerialize()
	{
		return \array_slice($this->getArrayCopy(), 0, 100);
	}

}
