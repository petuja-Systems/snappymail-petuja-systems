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
class HeaderCollection extends \MailSo\Base\Collection
{
	protected string $sParentCharset = '';

	function __construct(string $sRawHeaders = '', string $sParentCharset = '')
	{
		parent::__construct();
		if (\strlen($sRawHeaders)) {
			$this->Parse($sRawHeaders, $sParentCharset);
		}
	}

	public function append($oHeader, bool $bToTop = false) : void
	{
		assert($oHeader instanceof Header);
		parent::append($oHeader, $bToTop);
	}

	public function AddByName(string $sName, string $sValue, bool $bToTop = false) : self
	{
		$this->append(new Header($sName, $sValue), $bToTop);
		return $this;
	}

	public function SetByName(string $sName, string $sValue, bool $bToTop = false) : self
	{
		return $this->RemoveByName($sName)->Add(new Header($sName, $sValue), $bToTop);
	}

	public function ValueByName(string $sHeaderName, bool $bCharsetAutoDetect = false) : string
	{
		$oHeader = $this->GetByName($sHeaderName);
		return $oHeader ? ($bCharsetAutoDetect ? $oHeader->ValueWithCharsetAutoDetect() : $oHeader->Value()) : '';
	}

	public function ValuesByName(string $sHeaderName) : array
	{
		$aResult = array();
		$sHeaderNameLower = \strtolower($sHeaderName);
		foreach ($this as $oHeader) {
			if ($sHeaderNameLower === \strtolower($oHeader->Name())) {
				$aResult[] = $oHeader->Value();
			}
		}
		return $aResult;
	}

	public function RemoveByName(string $sHeaderName) : self
	{
		$sHeaderName = \strtolower($sHeaderName);
		$this->exchangeArray(array_filter($this->getArrayCopy(), function ($oHeader) use ($sHeaderName) {
			return $oHeader && \strtolower($oHeader->Name()) !== $sHeaderName;
		}));
		return $this;
	}

	public function GetAsEmailCollection(string $sHeaderName) : ?EmailCollection
	{
		if ($oHeader = $this->GetByName($sHeaderName)) {
			return new EmailCollection($oHeader->EncodedValue(), $oHeader->ParentCharset());
		}
		return new EmailCollection();
	}

	public function ParameterValue(string $sHeaderName, string $sParamName) : string
	{
		$oHeader = $this->GetByName($sHeaderName);
		$oParameters = $oHeader ? $oHeader->Parameters() : null;
		return (null !== $oParameters) ? $oParameters->ParameterValueByName($sParamName) : '';
	}

	public function GetByName(string $sHeaderName) : ?Header
	{
		$sHeaderNameLower = \strtolower($sHeaderName);
		foreach ($this as $oHeader) {
			if ($sHeaderNameLower === \strtolower($oHeader->Name())) {
				return $oHeader;
			}
		}
		return null;
	}

	public function SetParentCharset(string $sParentCharset) : self
	{
		if (\strlen($sParentCharset) && $this->sParentCharset !== $sParentCharset) {
			foreach ($this as $oHeader) {
				$oHeader->SetParentCharset($sParentCharset);
			}
			$this->sParentCharset = $sParentCharset;
		}
		return $this;
	}

	public function Parse(string $sRawHeaders, string $sParentCharset = '') : self
	{
		$this->Clear();

		if (\strlen($this->sParentCharset)) {
			$this->sParentCharset = $sParentCharset;
		}

		$aHeaders = \explode("\n", \str_replace("\r", '', $sRawHeaders));

		$sName = null;
		$sValue = null;
		foreach ($aHeaders as $sHeadersValue) {
			if (!\strlen($sHeadersValue)) {
				continue;
			}

			$sFirstChar = \substr($sHeadersValue, 0, 1);
			if ($sFirstChar !== ' ' && $sFirstChar !== "\t" && false === \strpos($sHeadersValue, ':')) {
				continue;
			}
			if (null !== $sName && ($sFirstChar === ' ' || $sFirstChar === "\t")) {
				$sValue = \is_null($sValue) ? '' : $sValue;

				if ('?=' === \substr(\rtrim($sHeadersValue), -2)) {
					$sHeadersValue = \rtrim($sHeadersValue);
				}

				// Only adjacent encoded words lose their separating whitespace (RFC 2047, 6.2).
				$continuation = \ltrim($sHeadersValue, " \t");
				if (!\str_ends_with($sValue, '?=') || !\str_starts_with($continuation, '=?')) {
					$sValue .= ' ';
				}
				$sValue .= $continuation;
			} else {
				if (null !== $sName) {
					$oHeader = Header::NewInstanceFromEncodedString($sName.': '.$sValue, $this->sParentCharset);
					if ($oHeader) {
						$this->append($oHeader);
					}

					$sName = null;
					$sValue = null;
				}

				$aHeaderParts = \explode(':', $sHeadersValue, 2);
				$sName = $aHeaderParts[0];
				$sValue = isset($aHeaderParts[1]) ? $aHeaderParts[1] : '';

				if ('?=' === \substr(\rtrim($sValue), -2)) {
					$sValue = \rtrim($sValue);
				}
			}
		}

		if (null !== $sName) {
			$oHeader = Header::NewInstanceFromEncodedString($sName.': '.$sValue, $this->sParentCharset);
			if ($oHeader) {
				$this->append($oHeader);
			}
		}

		return $this;
	}

	/**
	 * https://www.rfc-editor.org/rfc/rfc8601
	 * dkim=pass header.d=domain.tld header.s=s1 header.b=F2SfoZWw;
	 * spf=pass (ORIGINATING: domain of "snappymail@domain.tld" designates 0.0.0.0 as permitted sender) smtp.mailfrom="snappymail@domain.tld";
	 * dmarc=fail reason="SPF not aligned (relaxed), DKIM not aligned (relaxed)" header.from=domain.tld (policy=none)
	 *
	 * @return array for each method a list of [status, checked domain, full text]
	 */
	public function AuthStatuses() : array
	{
		$aResult = [
			'dkim' => [],
			'dmarc' => [],
			'spf' => []
		];
		// A comment, can be nested and contain any text. One without its end reaches to the end of the line.
		$sComment = '(?<c>\\((?:[^()\\\\]++|\\\\.|(?&c))*+(?:\\)|\\\\?$))';
		$sQuoted = '"(?:[^"\\\\]++|\\\\.)*+(?:"|\\\\?$)';
		$aProperties = ['dkim' => 'header\.(?:d|i)', 'dmarc' => 'header\.from', 'spf' => 'smtp\.(?:mailfrom|helo)'];
		$sServer = null;
		$bFirst = true;
		$aHeaders = $this->ValuesByName(Enumerations\Header::AUTHENTICATION_RESULTS);
		foreach ($aHeaders as $sHeaderValue) {
			// Split at each semicolon that is not inside a quoted string or a comment
			\preg_match_all("/(?:{$sQuoted}|{$sComment}|[^;])++/s", \preg_replace('/\s+/', ' ', $sHeaderValue), $aLines);
			$aLines = $aLines[0] ?? [];
			// The name of the server comes first, some servers leave it out
			$sId = \preg_match('/^\s*[a-z]+\s*=/i', $aLines[0] ?? '') ? '' : (string) \strtok(\strtolower(\array_shift($aLines) ?? ''), ' ');
			// The own server adds its results on top. Everything of another server came with the message.
			$sServer ??= $sId;
			if ($sServer !== $sId) {
				continue;
			}
			$aFound = [];
			foreach ($aLines as $sLine) {
				$sPlain = (string) \preg_replace("/{$sQuoted}(*SKIP)(*FAIL)|{$sComment}/s", ' ', $sLine);
				if (\preg_match('/^\s*(dkim|dmarc|spf)\s*=\s*([a-z0-9]+)/i', $sPlain, $aStatus)) {
					$sType = \strtolower($aStatus[1]);
					// The domain of the address or domain
					$sDomain = \preg_match("/\\s{$aProperties[$sType]}\\s*=\\s*((?:{$sQuoted}|[^\\s\"])++)/i", $sPlain, $aDomain)
						? \strtolower(\trim(\substr('@' . $aDomain[1], 1 + \strrpos('@' . $aDomain[1], '@')), '"'))
						: '';
					$aFound[$sType][] = array(\strtolower($aStatus[2]), $sDomain, \trim($sLine));
				}
			}
			// For each method only the first header counts. A later one can be forged with the name of the server,
			// so it confirms nothing unless the server already confirmed the visible sender by DMARC.
			if ($bFirst || 'pass' === ($aResult['dmarc'][0][0] ?? '')) {
				$aResult = \array_filter($aResult) + $aFound + $aResult;
			} else foreach ($aFound as $sType => $aStatuses) {
				$aResult[$sType] = $aResult[$sType] ?: \array_values(\array_filter($aStatuses, fn($a) => 'pass' !== $a[0]));
			}
			$bFirst = false;
		}
		if (!\count($aHeaders)) {
			// X-DKIM-Authentication-Results: signer="hostinger.com" status="pass"
			$aHeaders = $this->ValuesByName(Enumerations\Header::X_DKIM_AUTHENTICATION_RESULTS);
			foreach ($aHeaders as $sHeaderValue) {
				$aStatus = array();
				$aHeader = array();
				$sHeaderValue = \preg_replace('/[\\r\\n\\t\\s]+/', ' ', $sHeaderValue);
				if (\preg_match('/status[\\s]?=[\\s]?"([a-zA-Z0-9]+)"/i', $sHeaderValue, $aStatus) && !empty($aStatus[1])
				 && \preg_match('/signer[\\s]?=[\\s]?"([^";]+)"/i', $sHeaderValue, $aHeader) && !empty($aHeader[1])
				) {
					$aResult['dkim'][] = array(\strtolower($aStatus[1]), \strtolower(\trim($aHeader[1])), $sHeaderValue);
				}
			}
		}

		return $aResult;
	}

	public function __toString() : string
	{
		return \implode("\r\n", $this->getArrayCopy());
	}

	#[\ReturnTypeWillChange]
	public function jsonSerialize()
	{
		return array(
			'@Object' => 'Collection/MimeHeaderCollection',
			'@Collection' => $this->getArrayCopy()
		);
	}
}
