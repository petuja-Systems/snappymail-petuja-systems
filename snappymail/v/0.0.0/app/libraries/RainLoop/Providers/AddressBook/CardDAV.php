<?php

namespace RainLoop\Providers\AddressBook;

use SnappyMail\DAV\Client as DAVClient;

trait CardDAV
{
	private $aDAVConfig = ['Mode' => 0];
	private string $davAllowedOrigins = '';

	public function setDAVClientConfig(?array $aConfig, string $allowedOrigins = '')
	{
		$this->davAllowedOrigins = $allowedOrigins;
		if (isset($aConfig['User'], $aConfig['Password'], $aConfig['Url']) && !empty($aConfig['Mode'])) {
			$this->aDAVConfig = $aConfig;
		} else {
			$this->aDAVConfig = ['Mode' => 0];
		}
	}

	/** Why the server or address book can't be used, for a text the user understands */
	private string $sDavProblem = '';

	private function noteDavProblem(\Throwable $oException) : void
	{
		if ($oException instanceof \SnappyMail\HTTP\Exception) {
			$iStatus = $oException->getCode();
			$sProblem = \in_array($iStatus, [401, 403]) ? 'login' : (500 > $iStatus ? 'address' : '');
		} else {
			$sProblem = \SnappyMail\HTTP\Request::RESPONSE_TOO_LARGE === $oException->getCode() ? 'size' : 'address';
		}
		// The most precise one counts, discovery tries several addresses
		if ($sProblem && 'login' !== $this->sDavProblem && 'size' !== $this->sDavProblem) {
			$this->sDavProblem = $sProblem;
		}
	}

	protected function isDAVReadWrite()
	{
		return 1 == $this->aDAVConfig['Mode'];
	}

	protected function prepareDavSyncData(DAVClient $oClient, string $sPath)
	{
		$mResult = false;
		$aResponse = null;
		try
		{
			$aResponse = $oClient->propFind($sPath, array(
				'{DAV:}getlastmodified',
				'{DAV:}resourcetype',
				'{DAV:}getetag'
			), 1);
		}
		catch (\Throwable $oException)
		{
			$this->noteDavProblem($oException);
			$this->logException($oException);
		}

		/**
		 * find every <response><href>*.vcf</href> with empty <resourcetype/>
		 */
		if (\is_array($aResponse) && $aResponse) {
			$mResult = array();
			foreach ($aResponse as $sKey => $aItem) {
				// The listed resource, as the server wrote it
				$sHref = $sKey;
				if (static::hasDAVCollection($aItem)) {
					if (DavBinding::canonical($sHref) !== DavBinding::canonical($oClient->collectionUri)) {
						return false;
					}
					continue;
				}
				if (!DavBinding::member($oClient->collectionUri, $sHref)) {
					return false;
				}
				// A failed member also appears here, with no successful properties.
				// Never infer deletions from a partial inventory.
				if (!\is_string($aItem['{DAV:}getetag'] ?? null)
					|| '' === \trim($aItem['{DAV:}getetag'], " \t\r\n\"'")) {
					return false;
				}
				$sKey = \rtrim(\trim($sKey), '\\/');
				if (!\preg_match('/\/([^\/?]+)$/', $sKey, $aMatch)) {
					return false;
				}
				$sVcfFileName = \rawurldecode($aMatch[1]);
				$sKeyID = \preg_replace('/\.vcf$/i', '', $sVcfFileName);
				if ('' === $sKeyID || isset($mResult[$sKeyID])) {
					return false;
				}

				// The ETag is sent back in If-Match
				if (\preg_match('/[\x00-\x1F\x7F]/', \trim($aItem['{DAV:}getetag']))) {
					return false;
				}

				$mResult[$sKeyID] = array(
					'deleted' => false,
					'uid' => $sKeyID,
					'vcf' => $sVcfFileName,
					'href' => $sHref,
					'etag' => static::davEtag($aItem['{DAV:}getetag']),
					'lastmodified' => '',
					'changed' => 0
				);

				if (isset($aItem['{DAV:}getlastmodified'])) {
					$mResult[$sKeyID]['lastmodified'] = $aItem['{DAV:}getlastmodified'];
					$mResult[$sKeyID]['changed'] = \MailSo\Base\DateTimeHelper::ParseRFC2822DateString(
						$aItem['{DAV:}getlastmodified']);
				} else {
					$mResult[$sKeyID]['changed'] = \MailSo\Base\DateTimeHelper::TryToParseSpecEtagFormat($mResult[$sKeyID]['etag']);
					$mResult[$sKeyID]['lastmodified'] = 0 < $mResult[$sKeyID]['changed'] ?
						\gmdate('c', $mResult[$sKeyID]['changed']) : '';
				}

				$mResult[$sKeyID]['changed_'] = \gmdate('c', $mResult[$sKeyID]['changed']);
			}
		}

		return $mResult;
	}

	/**
	 * An ETag is opaque: only the quotes around a strong one are removed,
	 * so a weak one keeps its W/"..." form.
	 */
	private static function davEtag(string $sEtag) : string
	{
		$sEtag = \trim($sEtag);
		return 1 < \strlen($sEtag) && '"' === $sEtag[0] && '"' === $sEtag[-1] ? \substr($sEtag, 1, -1) : $sEtag;
	}

	/** Whether the value can stand in If-Match: known, not weak, no quote or control character */
	private static function isStrongEtag(string $sEtag) : bool
	{
		return '' !== $sEtag && !\preg_match('/["\x00-\x1F\x7F]/', $sEtag);
	}

	/** True when the listed version is gone from the server */
	protected function deleteDavResource(DAVClient $oClient, array $aRemote) : bool
	{
		if (!static::isStrongEtag($aRemote['etag'])) {
			\SnappyMail\Log::warning('PdoAddressBook', 'Remote deletion needs a strong ETag');
			return false;
		}
		$iStatus = 0;
		$this->davClientRequest($oClient, 'DELETE', $aRemote['href'], null, ['If-Match: "' . $aRemote['etag'] . '"'], $iStatus);
		// 404 and 410: already removed. 202, 409, 412, other errors and a lost reply leave it open.
		return \in_array($iStatus, [200, 204, 404, 410], true);
	}

	protected function davClientRequest(DAVClient $oClient, string $sCmd, string $sUrl, $mData = null, array $aHeaders = [], ?int &$iStatus = null) : ?\SnappyMail\HTTP\Response
	{
		$iStatus = 0;
		\MailSo\Base\Utils::ResetTimeLimit();

		$this->logWrite($sCmd.' '.$sUrl.(('PUT' === $sCmd || 'POST' === $sCmd) && null !== $mData ? ' ('.\strlen($mData).')' : ''),
			\LOG_INFO, 'DAV');

		try
		{
			$sBody = null;
			if (('PUT' === $sCmd || 'POST' === $sCmd) && null !== $mData) {
				// The HTTP client sends each entry as a complete header line
				\array_unshift($aHeaders, 'Content-Type: text/vcard; charset=utf-8');
				$sBody = $mData;
			}
			$oResponse = $oClient->request($sCmd, $sUrl, $sBody, $aHeaders);
			$iStatus = $oResponse->status;
			return $oResponse;
//			if ('GET' === $sCmd) {
//				$this->oLogger->WriteDump($aResponse, \LOG_INFO, 'DAV');
//			}
		}
		catch (\Throwable $oException)
		{
			if ($oException instanceof \SnappyMail\HTTP\Exception) {
				$iStatus = $oException->getCode();
			}
			$this->logException($oException);
		}

		return null;
	}

	private function detectionPropFind(DAVClient $oClient, string $sPath) : ?array
	{
		try
		{
			return $oClient->propFind($sPath, array(
				'{DAV:}current-user-principal',
				'{DAV:}resourcetype',
				'{DAV:}displayname',
				'{urn:ietf:params:xml:ns:carddav}addressbook-home-set'
			), 1);
		}
		catch (\SnappyMail\DAV\UriException $oException)
		{
			throw $oException;
		}
		catch (\Throwable $oException)
		{
			// Many servers refuse or do not know this one
			'/.well-known/carddav' === $sPath || $this->noteDavProblem($oException);
			$this->logException($oException);
		}

		return null;
	}

	private function getContactsPaths(DAVClient $oClient, string $sPath) : array
	{
		$aContactsPaths = array();

		$sCurrentUserPrincipal = '';
		$sAddressbookHomeSet = '';

		$aResponse = $this->detectionPropFind($oClient, '/.well-known/carddav')
			?: $this->detectionPropFind($oClient, $sPath);

		$sNextPath = '';
		$sFirstNextPath = '';
		if (\is_array($aResponse)) {
			foreach ($aResponse as $sPropPath => $aItem) {
				if (empty($sAddressbookHomeSet) && !empty($aItem['{urn:ietf:params:xml:ns:carddav}addressbook-home-set']['{DAV:}href'])
				 && false === \strpos($aItem['{urn:ietf:params:xml:ns:carddav}addressbook-home-set']['{DAV:}href'], '/calendar-proxy'))
				{
					$sAddressbookHomeSet = $aItem['{urn:ietf:params:xml:ns:carddav}addressbook-home-set']['{DAV:}href'];
					continue;
				}

				if (empty($sCurrentUserPrincipal) && !empty($aItem['{DAV:}current-user-principal']['{DAV:}href'])) {
					$sCurrentUserPrincipal = $aItem['{DAV:}current-user-principal']['{DAV:}href'];
					continue;
				}

				if (!empty($sPropPath)) {
					if (empty($sFirstNextPath)) {
						$sFirstNextPath = $sPropPath;
					}

					if (empty($sNextPath)) {
						if (static::hasDAVCollection($aItem)) {
							$sNextPath = $sPropPath;
							continue;
						}
					}
				}
			}

			if (empty($sNextPath) && empty($sCurrentUserPrincipal) && empty($sAddressbookHomeSet) && !empty($sFirstNextPath)) {
				$sNextPath = $sFirstNextPath;
			}
		}

		if (empty($sCurrentUserPrincipal) && empty($sAddressbookHomeSet)) {
			if (empty($sNextPath)) {
				return $aContactsPaths;
			}

			if ($oClient->resolveUri($sPath) !== $sNextPath) {
				$aResponse = $this->detectionPropFind($oClient, $sNextPath);
				if (\is_array($aResponse)) {
					foreach ($aResponse as $aItem) {
						if (empty($sAddressbookHomeSet) && !empty($aItem['{urn:ietf:params:xml:ns:carddav}addressbook-home-set']['{DAV:}href']) &&
							false === \strpos($aItem['{urn:ietf:params:xml:ns:carddav}addressbook-home-set']['{DAV:}href'], '/calendar-proxy'))
						{
							$sAddressbookHomeSet = $aItem['{urn:ietf:params:xml:ns:carddav}addressbook-home-set']['{DAV:}href'];
							continue;
						}

						if (empty($sCurrentUserPrincipal) && !empty($aItem['{DAV:}current-user-principal']['{DAV:}href'])) {
							$sCurrentUserPrincipal = $aItem['{DAV:}current-user-principal']['{DAV:}href'];
							continue;
						}
					}
				}
			}
		}

		if (empty($sAddressbookHomeSet)) {
			if (empty($sCurrentUserPrincipal)) {
				return $aContactsPaths;
			}

			$aResponse = $this->detectionPropFind($oClient, $sCurrentUserPrincipal);
			if (\is_array($aResponse)) {
				foreach ($aResponse as $aItem) {
					if (empty($sAddressbookHomeSet) && !empty($aItem['{urn:ietf:params:xml:ns:carddav}addressbook-home-set']['{DAV:}href']) &&
						false === \strpos($aItem['{urn:ietf:params:xml:ns:carddav}addressbook-home-set']['{DAV:}href'], '/calendar-proxy'))
					{
						$sAddressbookHomeSet = $aItem['{urn:ietf:params:xml:ns:carddav}addressbook-home-set']['{DAV:}href'];
						continue;
					}
				}
			}
		}

		if (empty($sAddressbookHomeSet)) {
			return $aContactsPaths;
		}

		$aResponse = $this->detectionPropFind($oClient, $sAddressbookHomeSet);
		if (\is_array($aResponse)) {
			foreach ($aResponse as $sPropPath => $aItem) {
				if (!empty($sPropPath) && static::hasDAVCollection($aItem)
				 && \in_array('{urn:ietf:params:xml:ns:carddav}addressbook', $aItem['{DAV:}resourcetype']))
				{
					$aContactsPaths[$sPropPath] = isset($aItem['{DAV:}displayname']) ? \trim($aItem['{DAV:}displayname']) : '';
				}
			}
		}

		return $aContactsPaths;
	}

	/**
	 * Checks if remote path resourcetype is an addressbook
	 */
	private function checkContactsPath(DAVClient $oClient, string $sPath) : bool
	{
		$aResponse = null;
		try
		{
			$aResponse = $oClient->propFind($sPath, array(
				'{DAV:}resourcetype'
			), 1);
		}
		catch (\SnappyMail\DAV\UriException $oException)
		{
			throw $oException;
		}
		catch (\Throwable $oException)
		{
			$this->noteDavProblem($oException);
			$this->logException($oException);
		}

		$bGood = false;
		if (\is_array($aResponse)) {
			foreach ($aResponse as $sKey => $aItem) {
				if (!empty($sKey) && static::hasDAVCollection($aItem)
				 && \in_array('{urn:ietf:params:xml:ns:carddav}addressbook', $aItem['{DAV:}resourcetype']))
				{
					$bGood = true;
				}
			}
			if ($bGood) {
				$oClient->urlPath = $sPath;
			}
		}

		return $bGood;
	}

	private function getDavClientFromUrl(string $sUrl, string $sUser,
		#[\SensitiveParameter]
		string $sPassword,
		string $sProxy = ''
	) : DAVClient
	{
		$aUrl = DavOriginPolicy::endpoint($sUrl);

		$aSettings = array(
			'baseUri' => $aUrl['origin'] . '/',
			'userName' => $sUser,
			'password' => $sPassword
		);

		$this->logMask($sPassword);

		if (!empty($sProxy)) {
			$aSettings['proxy'] = $sProxy;
		}

		$oClient = new DAVClient($aSettings);

		$oClient->urlPath = \rtrim($aUrl['path'], '/') . '/';

		$this->logWrite('DavClient: User: '.$aSettings['userName'].', Url: '.$sUrl, \LOG_INFO, 'DAV');

		return $oClient;
	}

	protected function getDavClient() : ?DAVClient
	{
		if (!$this->aDAVConfig['Mode'] || !DavOriginPolicy::allows(
			$this->aDAVConfig['Url'], $this->davAllowedOrigins)) {
			$this->sDavProblem = 'origin';
			return null;
		}
		$sUrl = $this->aDAVConfig['Url'];
		$sUser = $this->aDAVConfig['User'];
		$sPassword = $this->aDAVConfig['Password'];
		$sProxy = '';

		$aMatch = array();
		$sUserAddressBookNameName = '';

		if (\preg_match('/\|(.+)$/', $sUrl, $aMatch) && !empty($aMatch[1])) {
			$sUserAddressBookNameName = \trim($aMatch[1]);
			$sUserAddressBookNameName = \mb_strtolower($sUserAddressBookNameName);

			$sUrl = \preg_replace('/\|(.+)$/', '', $sUrl);
		}

		$oClient = $this->getDavClientFromUrl($sUrl, $sUser, $sPassword, $sProxy);

		$sPath = $oClient->urlPath;

		$bGood = true;
		if ('' === $sPath || '/' === $sPath || !$this->checkContactsPath($oClient, $sPath)) {
			/**
			 * Path is not an addressbook, try to find it
			 */
			$aPaths = $this->getContactsPaths($oClient, $sPath);
			$this->oLogger->WriteDump($aPaths);

			$sNewPath = '';
			if (\is_array($aPaths)) {
				if (1 < \count($aPaths)) {
					if ('' !== $sUserAddressBookNameName) {
						foreach ($aPaths as $sKey => $sValue) {
							$sValue = \mb_strtolower(\trim($sValue));
							if ($sValue === $sUserAddressBookNameName) {
								$sNewPath = $sKey;
								break;
							}
						}
					}

					if (empty($sNewPath)) {
						foreach ($aPaths as $sKey => $sValue) {
							$sValue = \mb_strtolower($sValue);
							if (\in_array($sValue, array('contacts', 'default', 'addressbook', 'address book'))) {
								$sNewPath = $sKey;
								break;
							}
						}
					}
				}

				if (empty($sNewPath)) {
					foreach ($aPaths as $sKey => $sValue) {
						$sNewPath = $sKey;
						break;
					}
				}
			}

			$bGood = $sNewPath && $this->checkContactsPath($oClient, $sNewPath);
			if (!$bGood) {
				$this->logWrite('Contacts path not found at: '.$sPath, \LOG_INFO, 'DAV');
			}
		}

		return $bGood ? $oClient : null;
	}

	private static function hasDAVCollection($aItem)
	{
		return !empty($aItem['{DAV:}resourcetype'])
			&& \is_array($aItem['{DAV:}resourcetype'])
			&& \in_array('{DAV:}collection', $aItem['{DAV:}resourcetype']);
	}

}
