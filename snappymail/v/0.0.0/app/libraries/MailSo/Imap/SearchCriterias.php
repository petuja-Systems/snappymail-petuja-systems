<?php

/*
 * This file is part of MailSo.
 *
 * (c) 2014 Usenko Timur
 * (c) 2021 DJMaze
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace MailSo\Imap;

/**
 * @category MailSo
 * @package Mail
 */
class SearchCriterias
{
	const
		RegEx = 'in|e?mail|from|to|subject|has|is|date|since|before|text|body|size|larger|bigger|smaller|maxsize|minsize|keyword|older_than|newer_than|on|senton|sentsince|sentbefore|header';
	/**
		https://datatracker.ietf.org/doc/html/rfc3501#section-6.4.4

		✔ ALL
			All messages in the mailbox; the default initial key for
			ANDing.

		☐ BCC <string>
			Messages that contain the specified string in the envelope
			structure's BCC field.

		✔ BEFORE <date>
			Messages whose internal date (disregarding time and timezone)
			is earlier than the specified date.

		✔ BODY <string>
			Messages that contain the specified string in the body of the
			message.

		✔ CC <string>
			Messages that contain the specified string in the envelope
			structure's CC field.

		✔ FROM <string>
			Messages that contain the specified string in the envelope
			structure's FROM field.

		✔ HEADER <field-name> <string>
			Messages that have a header with the specified field-name (as
			defined in [RFC-2822]) and that contains the specified string
			in the text of the header (what comes after the colon). If the
			string to search is zero-length, this matches all messages that
			have a header line with the specified field-name regardless of
			the contents.

		✔ KEYWORD <flag>
			Messages with the specified keyword flag set.

		✔ LARGER <n>
			Messages with an [RFC-2822] size larger than the specified
			number of octets.

		☐ NOT <search-key>
			Messages that do not match the specified search key.

		✔ ON <date>
			Messages whose internal date (disregarding time and timezone)
			is within the specified date.

		✔ OR <search-key1> <search-key2>
			Messages that match either search key.

		✔ SENTBEFORE <date>
			Messages whose [RFC-2822] Date: header (disregarding time and
			timezone) is earlier than the specified date.

		✔ SENTON <date>
			Messages whose [RFC-2822] Date: header (disregarding time and
			timezone) is within the specified date.

		✔ SENTSINCE <date>
			Messages whose [RFC-2822] Date: header (disregarding time and
			timezone) is within or later than the specified date.

		✔ SINCE <date>
			Messages whose internal date (disregarding time and timezone)
			is within or later than the specified date.

		✔ SMALLER <n>
			Messages with an [RFC-2822] size smaller than the specified
			number of octets.

		✔ SUBJECT <string>
			Messages that contain the specified string in the envelope
			structure's SUBJECT field.

		✔ TEXT <string>
			Messages that contain the specified string in the header or
			body of the message.

		✔ TO <string>
			Messages that contain the specified string in the envelope
			structure's TO field.

		☐ UID <sequence set>
			Messages with unique identifiers corresponding to the specified
			unique identifier set. Sequence set ranges are permitted.

		☐ UNKEYWORD <flag>
			Messages that do not have the specified keyword flag set.

		✔ FLAGGED
		✔ UNFLAGGED
		✔ SEEN
		✔ UNSEEN
		✔ ANSWERED
		✔ UNANSWERED
		☐ DELETED
		☐ UNDELETED
		☐ DRAFT
		☐ UNDRAFT
		X NEW
		X OLD
		X RECENT
	*/

	private array $criterias = [];
	public bool $fuzzy = false;

	function prepend(string $rule)
	{
		\array_unshift($this->criterias, $rule);
	}

	function __toString() : string
	{
		if ($this->fuzzy) {
			$keys = ['BCC','BODY','CC','FROM','SUBJECT','TEXT','TO'];
			foreach ($this->criterias as $i => $key) {
				if (\in_array($key, $keys)) {
					$this->criterias[$i] = "FUZZY {$key}";
				}
			}
		}
		$sCriteriasResult = \trim(\implode(' ', $this->criterias));
		return $sCriteriasResult ?: 'ALL';
	}

	public static function fromString(\MailSo\Imap\ImapClient $oImapClient, string $sFolderName, string $sSearch, bool $bHideDeleted, bool &$bUseCache = true) : self
	{
		$iTimeFilter = 0;
		$aCriteriasResult = array();

		$sSearch = \trim($sSearch);

		// The unread filter can follow any search, also plain text: 'invoice&unseen'
		$bUnseen = \str_ends_with(\strtolower($sSearch), '&unseen');
		if ($bUnseen) {
			$sSearch = \rtrim(\substr($sSearch, 0, -7));
			$bUseCache = false;
		}

		if (\strlen($sSearch)) {
			$aLines = \preg_match('/^('.static::RegEx.'):/i', $sSearch)
				? static::parseSearchString($sSearch)
				: static::parseQueryString($sSearch);

			// Nothing may be ignored silently, so everything else is a text to search for
			$aLines = $aLines ?: [['PLAIN', $sSearch]];
			foreach ($aLines as [$sName, $sRawValue]) {
				switch ($sName) {
					case 'IN':
						if ('all' !== $sRawValue && $oImapClient->hasCapability('MULTISEARCH')) {
							\array_unshift($aCriteriasResult, "IN ({$sRawValue} " . $oImapClient->EscapeFolderName($sFolderName) . ')');
						}
						break;

					case 'PLAIN':
						$sValue = static::escapeSearchString($oImapClient, $sRawValue);
						if ($oImapClient->Settings->fast_simple_search) {
							$aCriteriasResult[] = 'OR OR OR';
							$aCriteriasResult[] = 'FROM';
							$aCriteriasResult[] = $sValue;
							$aCriteriasResult[] = 'TO';
							$aCriteriasResult[] = $sValue;
							$aCriteriasResult[] = 'CC';
							$aCriteriasResult[] = $sValue;
							$aCriteriasResult[] = 'SUBJECT';
							$aCriteriasResult[] = $sValue;
						} else {
							$aCriteriasResult[] = 'TEXT';
							$aCriteriasResult[] = $sValue;
						}
						break;

					case 'EMAIL':
						$sValue = static::escapeSearchString($oImapClient, $sRawValue);
						$aCriteriasResult[] = 'OR OR';
						$aCriteriasResult[] = 'FROM';
						$aCriteriasResult[] = $sValue;
						$aCriteriasResult[] = 'TO';
						$aCriteriasResult[] = $sValue;
						$aCriteriasResult[] = 'CC';
						$aCriteriasResult[] = $sValue;
						break;

					case 'FROM':
					case 'SUBJECT':
					case 'BODY': // $sValue = \trim(\MailSo\Base\Utils::StripSpaces($sValue), '"');
						$aCriteriasResult[] = $sName;
						$aCriteriasResult[] = static::escapeSearchString($oImapClient, $sRawValue);
						break;
					case 'KEYWORD':
						$aCriteriasResult[] = $sName;
						$aCriteriasResult[] = static::escapeSearchString(
							$oImapClient,
							\MailSo\Base\Utils::Utf8ToUtf7Modified($sRawValue)
						);
						break;

					case 'TO':
						$sValue = static::escapeSearchString($oImapClient, $sRawValue);
						$aCriteriasResult[] = 'OR';
						$aCriteriasResult[] = 'TO';
						$aCriteriasResult[] = $sValue;
						$aCriteriasResult[] = 'CC';
						$aCriteriasResult[] = $sValue;
						break;

					case 'ATTACHMENT':
						// Simple, is not detailed search (Sometimes doesn't work)
						$aCriteriasResult[] = 'OR OR OR';
						$aCriteriasResult[] = 'HEADER Content-Type application/';
						$aCriteriasResult[] = 'HEADER Content-Type multipart/m';
						$aCriteriasResult[] = 'HEADER Content-Type multipart/signed';
						$aCriteriasResult[] = 'HEADER Content-Type multipart/report';
						break;

					case 'HEADER':
						$aValue = \explode(' ', $sRawValue, 2);
						$aCriteriasResult[] = 'HEADER '
							. static::escapeSearchString($oImapClient, $aValue[0])
							. ' '
							. static::escapeSearchString($oImapClient, $aValue[1] ?? '');
						break;

					case 'FLAGGED':
					case 'UNFLAGGED':
					case 'SEEN':
					case 'UNSEEN':
					case 'ANSWERED':
					case 'UNANSWERED':
					case 'DELETED':
					case 'UNDELETED':
						$aCriteriasResult[] = $sName;
						$bUseCache = false;
						break;

					case 'LARGER':
					case 'SMALLER':
						$aCriteriasResult[] = $sName;
						$aCriteriasResult[] = static::parseFriendlySize($sRawValue);
						break;

					case 'SINCE':
						$iTimeFilter = \max($iTimeFilter, static::parseSearchDate($sRawValue));
						break;
					case 'ON':
					case 'SENTON':
					case 'SENTSINCE':
					case 'SENTBEFORE':
					case 'BEFORE':
						$aCriteriasResult[] = $sName;
						$aCriteriasResult[] = \gmdate('j-M-Y', static::parseSearchDate($sRawValue));
						break;

					case 'DATE':
						$iDateStampFrom = $iDateStampTo = 0;
						$aDate = \explode('/', $sRawValue);
						if (2 === \count($aDate)) {
							if (\strlen($aDate[0])) {
								$iDateStampFrom = static::parseSearchDate($aDate[0]);
							}
							if (\strlen($aDate[1])) {
								$iDateStampTo = static::parseSearchDate($aDate[1]);
								$iDateStampTo += 60 * 60 * 24;
							}
						} else if (\strlen($sRawValue)) {
							$iDateStampFrom = static::parseSearchDate($sRawValue);
							$iDateStampTo = $iDateStampFrom + 60 * 60 * 24;
						}

						if (0 < $iDateStampFrom) {
							$iTimeFilter = \max($iTimeFilter, $iDateStampFrom);
						}

						if (0 < $iDateStampTo) {
							$aCriteriasResult[] = 'BEFORE';
							$aCriteriasResult[] = \gmdate('j-M-Y', $iDateStampTo);
						}
						break;

					// https://www.rfc-editor.org/rfc/rfc5032.html
					case 'OLDER':
					case 'YOUNGER':
						// time interval in seconds
						if ($oImapClient->hasCapability('WITHIN')) {
							$aCriteriasResult[] = $sName;
							$aCriteriasResult[] = (int) $sRawValue;
						} else if ('OLDER' === $sName) {
							$aCriteriasResult[] = 'BEFORE';
							$aCriteriasResult[] = \gmdate('j-M-Y', \time() - (int) $sRawValue);
						} else {
							$iTimeFilter = \max($iTimeFilter, \time() - (int) $sRawValue);
						}
						break;

					// https://github.com/the-djmaze/snappymail/issues/625
					case 'READ':
					case 'UNREAD':
						$aCriteriasResult[] = \str_replace('READ', 'SEEN', $sName);
						$bUseCache = false;
						break;
					case 'OLDER_THAN':
						$oDate = (new \DateTime())->sub(new \DateInterval('P' . \strtoupper($sRawValue)));
						if ($oImapClient->hasCapability('WITHIN')) {
							$aCriteriasResult[] = 'OLDER';
							$aCriteriasResult[] = \time() - $oDate->getTimestamp();
						} else {
							$aCriteriasResult[] = 'BEFORE';
							$aCriteriasResult[] = $oDate->format('j-M-Y');
						}
						break;
					case 'NEWER_THAN':
						$oDate = (new \DateTime())->sub(new \DateInterval('P' . \strtoupper($sRawValue)));
						if ($oImapClient->hasCapability('WITHIN')) {
							$aCriteriasResult[] = 'YOUNGER';
							$aCriteriasResult[] = \time() - $oDate->getTimestamp();
						} else {
							$iTimeFilter = \max(
								$iTimeFilter,
								(new \DateTime())->sub(new \DateInterval('P' . \strtoupper($sRawValue)))->getTimestamp()
							);
						}
						break;
				}
			}
		}

		if ($bUnseen && !\in_array('UNSEEN', $aCriteriasResult)) {
			$aCriteriasResult[] = 'UNSEEN';
		}

		if (0 < $iTimeFilter) {
			$aCriteriasResult[] = 'SINCE';
//			$aCriteriasResult[] = \gmdate('j-M-Y', $iTimeFilter);
			$aCriteriasResult[] = \gmdate('j-M-Y', $iTimeFilter);
		}

		if ($bHideDeleted && !\in_array('DELETED', $aCriteriasResult) && !\in_array('UNDELETED', $aCriteriasResult)) {
			$aCriteriasResult[] = 'UNDELETED';
		}

		if ($oImapClient->Settings->search_filter) {
			$aCriteriasResult[] = $oImapClient->Settings->search_filter;
		}

		$search = new self;
		$search->criterias = $aCriteriasResult;
		return $search;
	}

	public static function escapeSearchString(\MailSo\Imap\ImapClient $oImapClient, string $sSearch) : string
	{
		// https://github.com/the-djmaze/snappymail/issues/836
//		return $oImapClient->EscapeString($sSearch);
//		return \MailSo\Base\Utils::IsAscii($sSearch) || $oImapClient->hasCapability('QQMail'))
		if (\preg_match('/[\r\n\x00]/', $sSearch)) {
			throw new \ValueError('Disallowed CR, LF or NUL in a search string');
		}
		return (\MailSo\Base\Utils::IsAscii($sSearch) || !$oImapClient->hasCapability('LITERAL+'))
			? $oImapClient->EscapeString($sSearch)
			: '{'.\strlen($sSearch).'}'."\r\n{$sSearch}";
	}

	/**
	 * Timestamp of 2026-01-31, 2026/01/31 or 31.01.2026, else 0
	 */
	private static function parseSearchDate(string $sDate) : int
	{
		$sDate = \trim($sDate);
		if (\preg_match('#^(\d{4})([-/.])(\d{1,2})\2(\d{1,2})$#D', $sDate, $aMatch)) {
			[, $iYear, , $iMonth, $iDay] = $aMatch;
		} else if (\preg_match('#^(\d{1,2})([-.])(\d{1,2})\2(\d{4})$#D', $sDate, $aMatch)) {
			[, $iDay, , $iMonth, $iYear] = $aMatch;
		} else {
			return 0;
		}
		return \checkdate((int) $iMonth, (int) $iDay, (int) $iYear)
			? \gmmktime(0, 0, 0, (int) $iMonth, (int) $iDay, (int) $iYear)
			: 0;
	}

	/**
	 * Bytes of 500, 20K, 1.5M or 1 GB, else -1
	 */
	private static function parseFriendlySize(string $sSize) : int
	{
		return \preg_match('/^(\d{1,12}(?:[.,]\d+)?)\s*([KMG]?)B?$/Di', \trim($sSize), $aMatch)
			? (int) \min(2 ** 53, \round(\strtr($aMatch[1], ',', '.') * 1024 ** \strpos(' KMG', \strtoupper($aMatch[2]) ?: ' ')))
			: -1;
	}

	/**
	 * One condition as [name, value], or null when it is not known or the value makes no sense
	 */
	private static function condition(string $sName, string $sValue) : ?array
	{
		$sName = \strtoupper($sName);
		$sName = [
			'MAIL' => 'EMAIL',
			'TEXT' => 'BODY',
			'SIZE' => 'LARGER',
			'BIGGER' => 'LARGER',
			'MINSIZE' => 'LARGER',
			'MAXSIZE' => 'SMALLER'
		][$sName] ?? $sName;
		$sValue = \trim($sValue);
		switch ($sName) {
			case 'BODY':
			case 'EMAIL':
			case 'FROM':
			case 'TO':
			case 'SUBJECT':
			case 'KEYWORD':
			case 'HEADER':
				$bValid = \strlen($sValue);
				break;
			case 'IN':
				$sValue = \strtolower($sValue);
				$bValid = \in_array($sValue, ['all', 'subtree', 'subtree-one', 'mailboxes'], true);
				break;
			case 'SMALLER':
			case 'LARGER':
				$bValid = 0 <= static::parseFriendlySize($sValue);
				break;
			case 'SINCE':
			case 'ON':
			case 'SENTON':
			case 'SENTSINCE':
			case 'SENTBEFORE':
			case 'BEFORE':
				$bValid = static::parseSearchDate($sValue);
				break;
			case 'DATE':
				// One day or from/to
				$aDate = \explode('/', $sValue);
				$bValid = static::parseSearchDate($sValue) || (2 === \count($aDate) && \strlen($sValue) > 1
					&& (!\strlen($aDate[0]) || static::parseSearchDate($aDate[0]))
					&& (!\strlen($aDate[1]) || static::parseSearchDate($aDate[1])));
				break;
			case 'OLDER':
			case 'YOUNGER':
				$bValid = \ctype_digit($sValue) && 0 < (int) $sValue;
				break;
			case 'OLDER_THAN':
			case 'NEWER_THAN':
				$bValid = \preg_match('/^(?=\d)(\d{1,5}Y)?(\d{1,5}M)?(\d{1,5}W)?(\d{1,5}D)?$/Di', $sValue);
				break;
			case 'ATTACHMENT':
			case 'FLAGGED':
			case 'UNFLAGGED':
			case 'SEEN':
			case 'UNSEEN':
			case 'READ':
			case 'UNREAD':
			case 'ANSWERED':
			case 'UNANSWERED':
			case 'DELETED':
			case 'UNDELETED':
				$bValid = true;
				break;
			default:
				$bValid = false;
		}
		return $bValid ? [$sName, $sValue] : null;
	}

	/**
	 * SnappyMail search like: 'from=foo&to=test&unseen&flagged'
	 * Empty when the search is a text, like 'AT&T' or a single word
	 */
	private static function parseQueryString(string $sSearch) : array
	{
		if ('unseen' !== \strtolower($sSearch) && !\strpbrk($sSearch, '&=')) {
			return [];
		}
		$aResult = [];
		foreach (\explode('&', $sSearch) as $sParam) {
			[$sName, $sValue] = \array_map('urldecode', \explode('=', $sParam, 2)) + ['', ''];
			if ('' === $sParam || ('' === \trim($sValue) && \str_contains($sParam, '='))) {
				continue;
			}
			if ('DATE' === \strtoupper($sName) && !\str_contains($sValue, '/')) {
				$sValue .= '/';
			}
			$aCondition = static::condition($sName, $sValue);
			if (!$aCondition) {
				return [];
			}
			$aResult[] = $aCondition;
		}
		return $aResult;
	}

	/**
	 * RainLoop search like: 'from:"foo" to:"test" is:unseen,flagged'
	 * All that is no condition is a text to search for
	 */
	private static function parseSearchString(string $sSearch) : array
	{
		$sQuoted = '"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'';
		\preg_match_all('/(?:('.static::RegEx.'):\s*)?('.$sQuoted.'|\S+)/i', $sSearch, $aMatches, PREG_SET_ORDER);
		$aResult = [];
		$aText = [];
		foreach ($aMatches as [$sToken, $sName, $sValue]) {
			$aConditions = [null];
			if (\preg_match('/^(?:'.$sQuoted.')$/Ds', $sValue)) {
				$sValue = \preg_replace('/\\\\(.)/s', '$1', \substr($sValue, 1, -1));
			}
			$sName = \strtoupper($sName);
			if ('HAS' === $sName) {
				$aConditions = [\preg_match('/^(files?|attachments?)$/Di', $sValue) ? ['ATTACHMENT', ''] : null];
			} else if ('IS' === $sName) {
				$aConditions = \array_map(fn($sFlag) => static::condition(\trim($sFlag), ''), \explode(',', $sValue));
			} else if ($sName) {
				$aConditions = [static::condition($sName, $sValue)];
			}
			if (\in_array(null, $aConditions, true)) {
				$aText[] = $sName ? $sToken : $sValue;
			} else {
				$aText && $aResult[] = ['PLAIN', \implode(' ', $aText)];
				$aText = [];
				\array_push($aResult, ...$aConditions);
			}
		}
		$aText && $aResult[] = ['PLAIN', \implode(' ', $aText)];
		return $aResult;
	}
}
