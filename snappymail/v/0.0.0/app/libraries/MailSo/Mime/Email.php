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

use MailSo\Base\Utils;

/**
 * @category MailSo
 * @package Mime
 */
class Email implements \JsonSerializable
{
	/**
	 * display-name https://datatracker.ietf.org/doc/html/rfc2822#section-3.4
	 */
	private string $sDisplayName;

	/**
	 * addr-spec https://datatracker.ietf.org/doc/html/rfc2822#section-3.4.1
	 */
	private string $sEmail;

	private string $sDkimStatus = Enumerations\DkimStatus::NONE;

	/**
	 * @throws \ValueError
	 */
	function __construct(string $sEmail, string $sDisplayName = '')
	{
		if (!\strlen(\trim($sEmail)) && !\strlen(\trim($sDisplayName))) {
			throw new \ValueError;
		}

		$this->sEmail = \SnappyMail\IDN::emailToAscii(Utils::Trim($sEmail));

		$this->sDisplayName = Utils::Trim($sDisplayName);
	}

	/**
	 * Finds the last position of the quoted name, comment, address, encoded word or escaped character
	 * that starts at $iPos. Nothing inside of it is structure. Returns null for any other character.
	 * https://www.rfc-editor.org/rfc/rfc5322#section-3.2
	 *
	 * @param bool $bFirst Nothing of the same mailbox precedes $iPos
	 * @param array $aCache Of the same $sValue, to look for a missing quote only once
	 */
	public static function tokenEnd(string $sValue, int $iPos, bool $bFirst, array &$aCache) : ?int
	{
		$iLen = \strlen($sValue);
		switch ($sValue[$iPos])
		{
			case '"':
				$iEnd = isset($aCache['unclosed']) ? $iLen : $iPos + 1;
				while ($iEnd < $iLen && ($iEnd += \strcspn($sValue, '"\\', $iEnd)) < $iLen && '\\' === $sValue[$iEnd]) {
					$iEnd += 2;
				}
				if ($iEnd >= $iLen) {
					$aCache['unclosed'] = true;
					$iEnd = null;
				} else {
					// The found quote starts the next name, like in: 12" <address>, "Name" <address>
					$bStart = \strspn($sValue, " \t\r\n,;", $iEnd - 1, 1)
						&& $iEnd + 1 < $iLen && !\strspn($sValue, " \t\r\n<(,;\"", $iEnd + 1, 1);
					if ($bStart && ($aCache['odd'] ??= 1 & \substr_count(\preg_replace('/\\\\./s', '', $sValue), '"'))) {
						// Only possible when a quote is missing
						if (!$bFirst) {
							return null;
						}
						$iEnd = null;
					} else if (!$bFirst && \preg_match('/[a-z0-9\x80-\xFF]/i', $sValue[$iPos - 1])
					 && ($bStart || \strspn($sValue, " \t\r\n<,;", $iPos + 1, 1))) {
						// The quote belongs to the word before it
						return null;
					}
				}
				// "Last, First <address> without the second quote
				return $iEnd ?? ($bFirst ? $iPos + \strcspn($sValue, '<', $iPos) - 1 : null);

			case '(':
				// Comments can be nested, the limit keeps the work small
				$iDepth = 1;
				$iEnd = $iPos + 1;
				while (($iEnd += \strcspn($sValue, '()\\', $iEnd)) < $iLen) {
					if ('\\' === $sValue[$iEnd]) {
						++$iEnd;
					} else if ('(' === $sValue[$iEnd]) {
						if (20 < ++$iDepth) {
							return null;
						}
					} else if (!--$iDepth) {
						return $iEnd;
					}
					if (++$iEnd >= $iLen) {
						return null;
					}
				}
				return null;

			case '<':
				return \min($iPos + \strcspn($sValue, '>', $iPos), $iLen - 1);

			case '=':
				// https://www.rfc-editor.org/rfc/rfc2047#section-2
				return \preg_match('/\\G=\\?[^?\\s]++\\?[QB]\\?[^?\\s]*+\\?=/i', $sValue, $aMatch, 0, $iPos)
					? $iPos + \strlen($aMatch[0]) - 1 : null;

			case '\'':
				// 'Last, First' <address> is common, any other apostrophe belongs to a name or address
				return $bFirst && \preg_match('/\\G\'[^\'"<>]*+\'(?=\\s*+(?:\\([^()]*+\\)\\s*+)?<)/', $sValue, $aMatch, 0, $iPos)
					? $iPos + \strlen($aMatch[0]) - 1 : null;

			case '\\':
				return $iPos + 1 < $iLen && \strspn($sValue, '"\'()\\', $iPos + 1, 1) ? $iPos + 1 : null;
		}
		return null;
	}

	/**
	 * @throws \ValueError
	 */
	public static function Parse(string $sEmailAddress) : self
	{
		return static::parseMailbox($sEmailAddress, false);
	}

	private static function parseMailbox(string $sEmailAddress, bool $bDecoded) : self
	{
		// Encoded words are decoded at the end, their content must never be read as structure
		// https://www.rfc-editor.org/rfc/rfc2047#section-6.2
		$sEmailAddress = Utils::Trim(\preg_replace(['/\r?\n(?=[ \t])/', '/[\r\n\t]+/'], ['', ' '], $sEmailAddress));
		if (!\strlen(\trim($sEmailAddress))) {
			throw new \ValueError;
		}

		$sName = '';
		$sEmail = '';
		$sComment = '';
		// Everything outside of quotes, comments and angle brackets, once without encoded words
		$sText = '';
		$sPlainText = '';

		$bEmptyAddress = false;
		$aCache = array();
		$iLen = \strlen($sEmailAddress);
		for ($iPos = 0; $iPos < $iLen; ++$iPos) {
			$sChar = $sEmailAddress[$iPos];
			$iEnd = static::tokenEnd($sEmailAddress, $iPos, !$iPos, $aCache);
			$sToken = \substr($sEmailAddress, $iPos, ($iEnd ?? $iPos) - $iPos + 1);
			$iPos = $iEnd ?? $iPos;
			if ('<' === $sChar) {
				if (!\strlen($sName)) {
					$sName = \trim($sText);
				}
				$sAddress = \trim(\substr($sToken, \strrpos(\rtrim($sToken, '<> '), '<') ?: 0), '<> ');
				if (\strlen($sAddress)) {
					$sEmail = $sAddress;
				} else {
					$bEmptyAddress = true;
				}
			} else if (null !== $iEnd && '"' === $sChar && '"' === \substr($sToken, -1) && 1 < \strlen($sToken)) {
				$sName = \substr($sToken, 1, -1);
			} else if (null !== $iEnd && '(' === $sChar) {
				$sComment = $sToken;
			} else {
				$sText .= $sToken;
				$sPlainText .= null !== $iEnd && '=' === $sChar ? ' ' : $sToken;
			}
		}

		if (!\strlen($sEmail)) {
			if (\preg_match('/[^@\s<>]+@[^\s<>]+/', $sPlainText, $aRegs)) {
				$sEmail = $aRegs[0];
				$sText = \str_replace($sEmail, '', $sText);
			} else if (!$bDecoded && $sPlainText !== $sText && !\strlen($sName)) {
				// Some senders encode the name together with the only address
				return static::parseMailbox(Utils::DecodeHeaderValue($sEmailAddress), true);
			} else if ($bEmptyAddress) {
				throw new \ValueError;
			}
		}
		$sEmail = \rtrim(\preg_replace('/[\x00-\x1F\x7F]+/', '', $sEmail), '.');

		if (!\strlen($sName) && (!\strlen($sEmail) || !\strlen($sComment))) {
			$sName = $sText;
		}

		$sName = \preg_replace('/[\x00-\x1F\x7F]+/', ' ', Utils::DecodeHeaderValue($sName));
		$sName = \trim($sName);
		if (\str_starts_with($sName, '"')) {
			$sName = \trim($sName, '"');
		}
		$sName = \trim($sName, '\'');

		// Remove backslash
		$sName = \preg_replace('/\\\\(.)/s', '$1', $sName);

		return new self($sEmail, $sName);
	}

	public function GetEmail(bool $bUtf8 = false) : string
	{
		return $bUtf8 ? \SnappyMail\IDN::emailToUtf8($this->sEmail) : $this->sEmail;
	}

	public function GetDisplayName() : string
	{
		return $this->sDisplayName;
	}

	public function getLocalPart() : string
	{
		return Utils::getEmailAddressLocalPart($this->sEmail);
	}

	public function GetDomain(bool $bIdn = false) : string
	{
		return Utils::getEmailAddressDomain($this->GetEmail($bIdn));
	}

	public function SetDkimStatus(string $sDkimStatus)
	{
		$this->sDkimStatus = Enumerations\DkimStatus::normalizeValue($sDkimStatus);
	}

	public function ToString(bool $bConvertSpecialsName = false, bool $bUtf8 = false) : string
	{
		$sReturn = '';
		if (\strlen($this->sEmail)) {
			$sReturn = $this->GetEmail($bUtf8);
			$sBrackets = '<' . \str_replace(['<', '>'], '', $sReturn) . '>';
			$sDisplayName = $this->sDisplayName;
			if (\strlen($sDisplayName)) {
				$sDisplayName = \addcslashes($sDisplayName, '"\\');
				if ($bConvertSpecialsName) {
					$sDisplayName = Utils::EncodeHeaderValue($sDisplayName);
				}
				$sReturn = '"'.$sDisplayName.'" '.$sBrackets;
			} else if (!\preg_match('/^[^\s,;:()<>"\\\\?@]+@[^\s,;:()<>"\\\\?@]+$/D', $sReturn)) {
				// Without brackets it could be read as something else
				$sReturn = $sBrackets;
			}
		}
		return $sReturn;
	}

	public function __toString() : string
	{
		return $this->ToString();
	}

	#[\ReturnTypeWillChange]
	public function jsonSerialize()
	{
		return array(
			'@Object' => 'Object/Email',
			'name' => Utils::Utf8Clear($this->sDisplayName),
			'email' => Utils::Utf8Clear($this->GetEmail(true)),
			'dkimStatus' => $this->sDkimStatus
		);
	}
}
