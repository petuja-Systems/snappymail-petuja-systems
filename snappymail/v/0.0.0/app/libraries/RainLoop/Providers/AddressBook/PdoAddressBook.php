<?php

namespace RainLoop\Providers\AddressBook;

use
	Sabre\VObject\Component\VCard,
	RainLoop\Providers\AddressBook\Classes\Contact,
	RainLoop\Providers\AddressBook\Enumerations\PropertyType
;

class PdoAddressBook
	extends \RainLoop\Pdo\Base
	implements AddressBookInterface
{
	use CardDAV;

	private $iUserID = 0;

	private \RainLoop\Pdo\Settings $settings;

	private static $aSearchInFields = [
		PropertyType::EMAIl,
		PropertyType::FULLNAME,
		PropertyType::FIRST_NAME,
		PropertyType::LAST_NAME,
		PropertyType::NICK_NAME
	];

	public function __construct()
	{
		$oConfig = \RainLoop\Api::Config();
		$oSettings = new \RainLoop\Pdo\Settings;
		$oSettings->driver = static::validPdoType($oConfig->Get('contacts', 'type', 'sqlite'));
		if ('sqlite' === $oSettings->driver) {
			$sDsn = 'sqlite:' . APP_PRIVATE_DATA . 'AddressBook.sqlite';
			if (!$oConfig->Get('contacts', 'sqlite_global', \is_file(APP_PRIVATE_DATA . '/AddressBook.sqlite'))) {
				$oAccount = \RainLoop\Api::Actions()->getMainAccountFromToken(false);
				if ($oAccount) {
					$homedir = \RainLoop\Api::Actions()->StorageProvider()->GenerateFilePath(
						$oAccount,
						\RainLoop\Providers\Storage\Enumerations\StorageType::ROOT,
						true
					);
					// TODO: sync data on switch?
//					if (!\is_file($homedir . 'AddressBook.sqlite') && \is_file(APP_PRIVATE_DATA . '/AddressBook.sqlite')) {
//						\copy(APP_PRIVATE_DATA . '/AddressBook.sqlite', $homedir . 'AddressBook.sqlite');
//					}
					$sDsn = 'sqlite:' . $homedir . 'AddressBook.sqlite';
				}
			}
		} else {
			$sDsn = \trim($oConfig->Get('contacts', 'pdo_dsn', ''));
			$oSettings->user = \trim($oConfig->Get('contacts', 'pdo_user', ''));
			$oSettings->password = (string)$oConfig->Get('contacts', 'pdo_password', '');
			$sDsn = $oSettings->driver . ':' . \preg_replace('/^[a-z]+:/', '', $sDsn);
			if ('mysql' === $oSettings->driver) {
				$oSettings->sslCa = \trim($oConfig->Get('contacts', 'mysql_ssl_ca', ''));
				$oSettings->sslVerify = !!$oConfig->Get('contacts', 'mysql_ssl_verify', true);
				$oSettings->sslCiphers = \trim($oConfig->Get('contacts', 'mysql_ssl_ciphers', ''));
			}
		}

		$oSettings->dsn = $sDsn;
		$this->settings = $oSettings;

		$this->bExplain = false; // debug
	}

	public static function validPdoType(string $sType): string
	{
		$sType = \trim($sType);
		return \in_array($sType, static::getAvailableDrivers()) ? $sType : 'sqlite';
	}

	public function IsSupported() : bool
	{
		$aDrivers = static::getAvailableDrivers();
		return \is_array($aDrivers) && \in_array($this->settings->driver, $aDrivers);
	}

	public function SetEmail(string $sEmail) : bool
	{
		$this->iUserID = $this->getUserId($sEmail);
		return 0 < $this->iUserID;
	}

	/** Removes only the given tombstones, never one created during this run */
	private function flushDeletedContacts(array $aContactIds) : void
	{
		if ($aContactIds) {
			$this->prepareAndExecute('DELETE FROM rainloop_ab_contacts WHERE id_user = :id_user AND deleted = 1'
				. ' AND id_contact IN (' . \implode(',', \array_map('intval', $aContactIds)) . ')',
				array(':id_user' => array($this->iUserID, \PDO::PARAM_INT))
			);
		}
	}

	private function syncRows() : array
	{
		$oStmt = $this->prepareAndExecute('SELECT c.id_contact, c.id_contact_str, c.changed, c.deleted, c.etag,
				p.prop_value AS pending
			FROM rainloop_ab_contacts AS c
			LEFT JOIN rainloop_ab_properties AS p
				ON (p.id_contact = c.id_contact AND p.id_user = c.id_user AND p.prop_type = :prop_type)
			WHERE c.id_user = :id_user
			ORDER BY c.deleted DESC',
			array(
				':id_user' => array($this->iUserID, \PDO::PARAM_INT),
				':prop_type' => array(PropertyType::DAV_PENDING, \PDO::PARAM_INT)
			)
		);

		return $oStmt->fetchAll(\PDO::FETCH_ASSOC);
	}

	private function prepareDatabaseSyncData(array $rows, array $isolated) : array
	{
		$aResult = [];
		foreach ($rows as $aItem) {
			if (isset($isolated[$aItem['id_contact']])) {
				continue;
			}
			if ($aItem && isset($aItem['id_contact'], $aItem['id_contact_str'], $aItem['changed'], $aItem['deleted'], $aItem['etag']) &&
				!empty($aItem['id_contact_str'])) {
				$sKeyID = $aItem['id_contact_str'];

				// Deleted rows come first: a live contact with the same UID replaces them
				$aTombstones = $aResult[$sKeyID]['tombstones'] ?? array();
				if (!empty($aItem['deleted'])) {
					$aTombstones[$aItem['id_contact']] = (string) $aItem['etag'];
				}

				$aResult[$sKeyID] = array(
					'deleted' => !empty($aItem['deleted']),
					'id_contact' => $aItem['id_contact'],
					'uid' => $sKeyID,
					'etag' => (string) $aItem['etag'],
					'changed' => (int) $aItem['changed'],
					'pending' => !empty($aItem['pending']),
					'tombstones' => $aTombstones
				);
			}
		}
		return $aResult;
	}

	public function saveSyncSettings(string $url, string $user, callable $operation) : bool
	{
		return $this->withSyncLock(function () use ($url, $user, $operation) {
			if ('' !== $url) {
				$binding = new DavBinding($this->syncPath() . '.json');
				$exists = $this->prepareAndExecute('SELECT 1 FROM rainloop_ab_contacts WHERE id_user = :id_user LIMIT 1',
					[':id_user' => [$this->iUserID, \PDO::PARAM_INT]])->fetchColumn();
				if (!$exists) {
					$binding->reserve($url, $user);
				}
			}
			return $operation();
		});
	}

	protected function withSyncLock(callable $operation, ?int $userId = null) : bool
	{
		$userId ??= $this->iUserID;
		if (1 > $userId) {
			\SnappyMail\Log::warning('PdoAddressBook', 'Sync() invalid $iUserID');
			return false;
		}

		// A second run for the same account would resolve the same changes again
		$rLock = $this->lockSync($userId);
		if (!$rLock) {
			\SnappyMail\Log::warning('PdoAddressBook', 'Sync() cannot lock the address book');
			return false;
		}
		try {
			return $operation();
		} finally {
			\flock($rLock, LOCK_UN);
			\fclose($rLock);
		}
	}

	public function Sync(?callable $reload = null, string $confirmation = '') : bool
	{
		$aNotice = ['keptBoth' => false, 'deletionSkipped' => false];
		$this->sDavProblem = '';
		try {
			return $this->withSyncLock(function () use ($reload, $confirmation, &$aNotice) {
				if ($reload) {
					$this->setDAVClientConfig($reload(), $this->davAllowedOrigins);
				}
				return $this->synchronize($aNotice, $confirmation);
			});
		} finally {
			if (\array_filter($aNotice)) {
				\SnappyMail\HTTP\Stream::JSON(['ContactsSyncNotice' => $aNotice]);
			}
		}
	}

	private function syncPath(?int $userId = null) : string
	{
		return APP_PRIVATE_DATA . 'contacts-sync/' . \hash('sha256', $this->settings->dsn . "\n" . ($userId ?? $this->iUserID));
	}

	/** @return resource|null Held until the run ends; other accounts have their own file */
	private function lockSync(int $userId)
	{
		$sDirectory = APP_PRIVATE_DATA . 'contacts-sync';
		if (!\is_dir($sDirectory) && !@\mkdir($sDirectory, 0700) && !\is_dir($sDirectory)) {
			return null;
		}
		$rLock = @\fopen($this->syncPath($userId) . '.lock', 'c');
		if ($rLock && \flock($rLock, LOCK_EX)) {
			return $rLock;
		}
		$rLock && \fclose($rLock);
		return null;
	}

	private function synchronize(array &$aNotice, string $confirmation) : bool
	{
		try {
			$oClient = $this->getDavClient();
		} catch (\SnappyMail\DAV\UriException $e) {
			$this->logException($e);
			$oClient = null;
		}
		if (!$oClient) {
			\SnappyMail\Log::warning('PdoAddressBook', 'Sync() invalid DavClient');
			$aNotice['error'] = $this->sDavProblem ?: 'address';
			return false;
		}

		$sPath = $oClient->urlPath;

		$time = \microtime(true);
		$aRemoteSyncData = $this->prepareDavSyncData($oClient, $sPath);
		if (false === $aRemoteSyncData) {
			\SnappyMail\Log::info('PdoAddressBook', 'Sync() no data to sync');
			$aNotice['error'] = $this->sDavProblem;
			return false;
		}
		$time = \microtime(true) - $time;
		\SnappyMail\HTTP\Stream::JSON(['messsage'=>"Received ".\count($aRemoteSyncData)." remote contacts in {$time} seconds"]);
		\SnappyMail\Log::info('PdoAddressBook', \count($aRemoteSyncData) . ' remote contacts');

		// Bind the final listing after discovery and same-origin redirects.
		$sPath = $oClient->collectionUri;
		if ('/' !== \substr($sPath, -1)) {
			return false;
		}
		$oClient->pinCollection = true;
		$binding = new DavBinding($this->syncPath() . '.json');
		$rows = $this->syncRows();
		if (!$binding->check($sPath, $this->aDAVConfig['User'], $rows, $aRemoteSyncData, $confirmation, $aNotice,
			DavBinding::isAddress($sPath, $this->aDAVConfig['Url']))) {
			return !empty($aNotice['rebound']);
		}
		if (!$aRemoteSyncData && $binding->hasHistory($rows)) {
			// An empty listing cannot authorize deletions or receive pending uploads. Say what waits.
			$aNotice['heldBack'] = $this->isDAVReadWrite() && $binding->hasUnsent($rows);
			return true;
		}
		$aLocalSyncData = $this->prepareDatabaseSyncData($rows, $binding->isolated());
		unset($rows);
		\SnappyMail\Log::info('PdoAddressBook', \count($aLocalSyncData) . ' local contacts');

//		$this->oLogger->WriteDump($aRemoteSyncData);
//		$this->oLogger->WriteDump($aLocalSyncData);

		$bReadWrite = $this->isDAVReadWrite();

		/**
		 * SnappyMail 1a0c9872b (#2060): an empty list on either side is far more
		 * often a fault than a real "delete everything" (a fresh local store, a
		 * listing that failed to parse, a stale server index). Skip the deletions
		 * in that direction and let the following import/export reconcile.
		 */
		$iLocalLive = 0;
		foreach ($aLocalSyncData as $aGuardData) {
			if (empty($aGuardData['deleted'])) {
				++$iLocalLive;
			}
		}
		$iRemoteCount = \count($aRemoteSyncData);
		$bProtectRemote = (0 === $iLocalLive && 0 < $iRemoteCount);
		$bProtectLocal = (0 === $iRemoteCount && 0 < $iLocalLive);
		if ($bProtectRemote) {
			\SnappyMail\Log::warning('PdoAddressBook', "Sync() local store is empty while remote holds"
				. " {$iRemoteCount} contacts: importing only, no remote deletions");
		}
		if ($bProtectLocal) {
			\SnappyMail\Log::warning('PdoAddressBook', "Sync() remote listing is empty while local holds"
				. " {$iLocalLive} contacts: keeping local, no local deletions");
		}

		$bFailed = false;
		if ($bReadWrite) {
			\SnappyMail\Log::info('PdoAddressBook', 'Sync() is import and export');
		} else {
			\SnappyMail\Log::info('PdoAddressBook', 'Sync() is import only');
		}

		// Earlier versions decoded the names of the files twice
		foreach (\array_diff_key($aRemoteSyncData, $aLocalSyncData) as $sKey => $aRemote) {
			$sOldKey = \urldecode($sKey);
			$aData = $aLocalSyncData[$sOldKey] ?? null;
			if ($aData && !isset($aRemoteSyncData[$sOldKey]) && ($aData['deleted'] || '' !== $aData['etag'])) {
				$aLocalSyncData[$sKey] = $aData;
				unset($aLocalSyncData[$sOldKey]);
			}
		}

		// Deletions made here. A tombstone is only removed once its outcome is known.
		$aSettled = array();
		foreach ($aLocalSyncData as $sKey => $aData) {
			$aTombstones = $aData['tombstones'];
			// Read-only: the server stays authoritative and the contact is imported again.
			// A live contact with the same UID replaces its tombstones.
			if (!$aData['deleted'] || !$bReadWrite) {
				$aSettled += $aTombstones;
				continue;
			}
			unset($aLocalSyncData[$sKey]);
			$aRemote = $aRemoteSyncData[$sKey] ?? null;
			if (!$aRemote) {
				// Gone on the server too, but an empty listing is not trusted for that
				if (!$bProtectLocal) {
					$aSettled += $aTombstones;
				}
				continue;
			}
			// The listing predates what happens now: do not import this entry from it
			unset($aRemoteSyncData[$sKey]);
			if (!\in_array($aRemote['etag'], $aTombstones, true)) {
				// Not the version that was deleted: it stays, and comes back here
				\SnappyMail\HTTP\Stream::JSON(['messsage'=>"Restore local {$sKey}"]);
				if ($this->restoreContact($oClient, $aRemote, \array_key_first($aTombstones))) {
					$aSettled += \array_slice($aTombstones, 1, null, true);
					$aNotice['deletionSkipped'] = true;
				} else {
					$bFailed = true;
				}
			} else if ($bProtectRemote) {
				// The empty-store guard drops the deletions and imports
				$aSettled += $aTombstones;
				$aRemoteSyncData[$sKey] = $aRemote;
			} else {
				\SnappyMail\HTTP\Stream::JSON(['messsage'=>"Delete remote {$sKey}"]);
				if ($this->deleteDavResource($oClient, $aRemote)) {
					$aSettled += $aTombstones;
				} else {
					$bFailed = true;
				}
			}
		}
		$this->flushDeletedContacts(\array_keys($aSettled));

		// Gone on the server
		$aRemoved = array();
		if (!$bProtectLocal) {
			foreach ($aLocalSyncData as $sKey => $aData) {
				if ($aData['deleted'] || '' === $aData['etag'] || isset($aRemoteSyncData[$sKey])) {
					continue;
				}
				$iIdContact = (int) $aData['id_contact'];
				$bRemoved = $this->removeUneditedContact($iIdContact);
				if ($bRemoved) {
					$aRemoved[] = $iIdContact;
				} else if (null === $bRemoved) {
					$bFailed = true;
				} else if ('' !== $this->getPendingToken($iIdContact)) {
					// An edit that never reached the server outlives a remote deletion:
					// forget the old version so it counts as a new contact.
					$this->setEtag($iIdContact, '');
					$aLocalSyncData[$sKey]['etag'] = '';
				}
			}
		}
		if ($aRemoved) {
			\SnappyMail\HTTP\Stream::JSON(['messsage'=>'Delete local ' . \implode(', ', $aRemoved)]);
			\SnappyMail\Log::info('PdoAddressBook', \count($aRemoved) . ' local contacts removed');
		}

		// local is new, or edited while the server version is still the one it was based on
		if ($bReadWrite) {
			foreach ($aLocalSyncData as $sKey => $aData) {
				$aRemote = $aRemoteSyncData[$sKey] ?? null;
				$bNew = !$aRemote && '' === $aData['etag'];
				if (!$bNew && !($aRemote && $aData['pending'] && $aRemote['etag'] === $aData['etag'])) {
					continue;
				}
				// Without a strong ETag the server version cannot be protected
				if (!$bNew && !static::isStrongEtag($aRemote['etag'])) {
					\SnappyMail\Log::warning('PdoAddressBook', 'Update needs a strong ETag');
					$bFailed = true;
					continue;
				}
				\SnappyMail\HTTP\Stream::JSON(['messsage'=>"Update remote {$sKey}"]);
				$mID = $aData['id_contact'];
				// Read before the contact, so that an edit made during the PUT stays pending
				$sPending = $this->getPendingToken($mID);
				$oContact = $this->GetContactByID($mID);
				if (!$oContact) {
					\SnappyMail\Log::warning('PdoAddressBook', "Local contact {$sKey} not found");
					continue;
				}
				// Not every UID can be the name of a file. Stored first, so that the next sync
				// recognizes the contact when the answer gets lost.
				if ($bNew && !\preg_match('/^[A-Za-z0-9._~@:-]{1,200}$/D', $oContact->IdContactStr)) {
					$oContact->IdContactStr = \SnappyMail\UUID::generate();
					$this->prepareAndExecute('UPDATE rainloop_ab_contacts SET id_contact_str = :id_contact_str
						WHERE id_user = :id_user AND id_contact = :id_contact',
						array(
							':id_user' => array($this->iUserID, \PDO::PARAM_INT),
							':id_contact' => array($mID, \PDO::PARAM_INT),
							':id_contact_str' => array($oContact->IdContactStr, \PDO::PARAM_STR)
						)
					);
				}
				// Never replace a server version that we have not seen
				$aHeaders = array($bNew ? 'If-None-Match: *' : 'If-Match: "' . $aRemote['etag'] . '"');
				\SnappyMail\Log::info('PdoAddressBook', "Update contact {$sKey} in DAV");
				$iStatus = 0;
				$href = $aRemote ? $aRemote['href'] : $sPath . \rawurlencode($oContact->IdContactStr) . '.vcf';
				if (!DavBinding::member($sPath, $href)) {
					$bFailed = true;
					continue;
				}
				$oResponse = $this->davClientRequest($oClient, 'PUT', $href,
					$oContact->vCard->serialize() . "\r\n\r\n", $aHeaders, $iStatus);
				if (!$bNew && \in_array($iStatus, [400, 403, 409], true)) {
					// Earlier versions replaced the UID of a card by the name of its file, which a server can refuse
					$oRemoteVCard = $this->fetchDavVCard($oClient, $href);
					if ($oRemoteVCard && (string) $oRemoteVCard->UID !== (string) $oContact->vCard->UID) {
						$oContact->vCard->UID = (string) $oRemoteVCard->UID;
						$oResponse = $this->davClientRequest($oClient, 'PUT', $href,
							$oContact->vCard->serialize() . "\r\n\r\n", $aHeaders, $iStatus);
					}
				}
				// 202 only promises the write, so the edit stays pending
				if (!$oResponse || !\in_array($iStatus, [200, 201, 204], true)) {
					\SnappyMail\Log::warning('PdoAddressBook', "Update/create remote failed");
					$bFailed = true;
					continue;
				}
				// Without a strong ETag the stored one is outdated and the next sync imports the server copy
				$mEtag = $oResponse->getHeader('etag');
				$sEtag = \is_string($mEtag) ? static::davEtag($mEtag) : '';
				if (static::isStrongEtag($sEtag)) {
					$sDate = \trim((string) $oResponse->getHeader('date'));
					$iChanged = '' === $sDate ? \time() : \MailSo\Base\DateTimeHelper::ParseRFC2822DateString($sDate);
					$this->setEtag($mID, $sEtag, $iChanged);
				}
				$this->clearPendingToken($mID, $sPending);
				unset($oContact);
			}
		}

		// remote is new or differs from the version the local copy is based on
		foreach ($aRemoteSyncData as $sKey => $aData) {
			$aLocal = $aLocalSyncData[$sKey] ?? null;
			if ($aLocal && $aLocal['etag'] === $aData['etag']) {
				continue;
			}
			// Read-only: the tombstone is already gone
			if ($aLocal && $aLocal['deleted']) {
				$aLocal = null;
			}

			\SnappyMail\HTTP\Stream::JSON(['messsage'=>"Update local {$sKey}"]);

			$oVCard = $this->fetchDavVCard($oClient, $aData['href']);
			if (!$oVCard) {
				\SnappyMail\Log::error('PdoAddressBook', "Import remote contact {$sKey} failed");
				// An edit waiting for this version could not be handled
				$bFailed = $bFailed || !empty($aLocal['pending']);
				$aNotice['skipped'] = 1 + ($aNotice['skipped'] ?? 0);
				continue;
			}

			$sPending = '';
			$oLocalVCard = null;
			if ($aLocal) {
				// Asked here again, before loading: the user may have edited during this sync
				$sPending = $this->getPendingToken($aLocal['id_contact']);
				$oContact = $this->GetContactByID($aLocal['id_contact']);
				if (!$oContact) {
					// Deleted during this run: the next one compares that deletion with the server
					$bFailed = true;
					continue;
				}
				if ('' !== $sPending || static::isCastEtag($aLocal['etag'], $aData['etag'])) {
					$oLocalVCard = clone $oContact->vCard;
				}
				\SnappyMail\Log::info('PdoAddressBook', "Update local contact {$sKey}");
			} else {
				\SnappyMail\Log::info('PdoAddressBook', "Create local contact {$sKey}");
				$oContact = new Contact();
			}

			$oContact->IdContactStr = $aData['uid'];
			$oContact->setVCard($oVCard);
			$bConflict = $oLocalVCard && static::vCardContent($oLocalVCard) !== static::vCardContent($oContact->vCard);

			// The copy and the original are stored together or not at all
			$bStored = $this->inTransaction(function () use ($oContact, $oLocalVCard, $bConflict, $sPending, $aData) : bool {
				// Edited or deleted while being imported: leave it to the next sync
				if ('' !== $oContact->id && (!$this->lockContact((int) $oContact->id, false)
					|| $sPending !== $this->getPendingToken($oContact->id))) {
					return false;
				}
				// Both sides changed: keep the local version as an additional contact
				if ($bConflict) {
					$oLocalVCard->UID = \SnappyMail\UUID::generate();
					$oCopy = new Contact();
					$oCopy->setVCard($oLocalVCard);
					if (!$this->saveContact($oCopy, true)) {
						return false;
					}
				}
				// The listed ETag, not the GET header: only the former is compared again, and some
				// servers differ (compression suffixes). A change since the listing is imported next time.
				$oContact->Etag = $aData['etag'];
				return $this->saveContact($oContact, false);
			});
			if (!$bStored) {
				$bFailed = true;
			} else if ($bConflict) {
				\SnappyMail\Log::warning('PdoAddressBook', "Contact #{$oContact->id} changed on both sides, keeping both");
				\SnappyMail\HTTP\Stream::JSON(['messsage'=>"Conflict: keeping both versions of {$sKey}"]);
				$aNotice['keptBoth'] = true;
			}
			unset($oContact);
		}

		return !$bFailed;
	}

	private function fetchDavVCard(\SnappyMail\DAV\Client $oClient, string $sUrl) : ?VCard
	{
		$oResponse = $this->davClientRequest($oClient, 'GET', $sUrl);
		if ($oResponse) {
			$sBody = \trim($oResponse->body);

			// Remove UTF-8 BOM
			if ("\xef\xbb\xbf" === \substr($sBody, 0, 3)) {
				$sBody = \substr($sBody, 3);
			}

			if (!empty($sBody)) {
				try {
					$oVCard = \Sabre\VObject\Reader::read($sBody,
						\Sabre\VObject\Reader::OPTION_FORGIVING | \Sabre\VObject\Reader::OPTION_IGNORE_INVALID_LINES);
					return $oVCard instanceof VCard ? $oVCard : null;
				} catch (\Throwable $oExc) {
					$this->logException($oExc);
					$this->oLogger && $this->oLogger->WriteDump($sBody);
				}
			}
		}
		return null;
	}

	/** Brings the server version back into a locally deleted contact */
	private function restoreContact(\SnappyMail\DAV\Client $oClient, array $aRemote, int $iIdContact) : bool
	{
		$oVCard = $this->fetchDavVCard($oClient, $aRemote['href']);
		if (!$oVCard) {
			return false;
		}
		// All or nothing: a tombstone that stays keeps its old ETag and can never delete the newer version
		return true === $this->inTransaction(function () use ($oVCard, $aRemote, $iIdContact) : bool {
			if (!$this->lockContact($iIdContact, true)) {
				return false;
			}
			$oContact = new Contact();
			$oContact->id = (string) $iIdContact;
			$oContact->IdContactStr = $aRemote['uid'];
			$oContact->setVCard($oVCard);
			$oContact->Etag = $aRemote['etag'];
			if (!$this->saveContact($oContact, false)) {
				return false;
			}
			$this->prepareAndExecute('UPDATE rainloop_ab_contacts SET deleted = 0
				WHERE id_user = :id_user AND id_contact = :id_contact', array(
				':id_user' => array($this->iUserID, \PDO::PARAM_INT),
				':id_contact' => array($iIdContact, \PDO::PARAM_INT)
			));
			return true;
		});
	}

	/** Removes a contact the server dropped. False when it was edited or deleted meanwhile, null on failure. */
	private function removeUneditedContact(int $iIdContact) : ?bool
	{
		return $this->inTransaction(function () use ($iIdContact) : bool {
			if (!$this->lockContact($iIdContact, false) || '' !== $this->getPendingToken($iIdContact)) {
				return false;
			}
			$aParams = array(
				':id_user' => array($this->iUserID, \PDO::PARAM_INT),
				':id_contact' => array($iIdContact, \PDO::PARAM_INT)
			);
			$this->prepareAndExecute('DELETE FROM rainloop_ab_properties WHERE id_user = :id_user AND id_contact = :id_contact', $aParams);
			$this->prepareAndExecute('DELETE FROM rainloop_ab_contacts WHERE id_user = :id_user AND id_contact = :id_contact', $aParams);
			return true;
		});
	}

	/** For local writes only, never around network traffic. Stores all of it or, on false or an error, nothing. */
	private function atomically(callable $cWrite) : bool
	{
		$this->beginTransaction();
		try {
			$bResult = $cWrite();
			$bResult ? $this->commit() : $this->rollBack();
			return $bResult;
		} catch (\Throwable $oException) {
			$this->getPDO()->inTransaction() && $this->rollBack();
			throw $oException;
		}
	}

	/** Like atomically(), for a synchronization that goes on: null on an error */
	private function inTransaction(callable $cWrite) : ?bool
	{
		try {
			return $this->atomically($cWrite);
		} catch (\Throwable $oException) {
			$this->logException($oException);
			return null;
		}
	}

	/** Inside a transaction: blocks other writers of the row and checks that it is still (not) deleted */
	private function lockContact(int $iIdContact, bool $bDeleted) : bool
	{
		$aParams = array(
			':id_user' => array($this->iUserID, \PDO::PARAM_INT),
			':id_contact' => array($iIdContact, \PDO::PARAM_INT)
		);
		$this->prepareAndExecute('UPDATE rainloop_ab_contacts SET changed = changed
			WHERE id_user = :id_user AND id_contact = :id_contact', $aParams);
		$oStmt = $this->prepareAndExecute('SELECT deleted FROM rainloop_ab_contacts
			WHERE id_user = :id_user AND id_contact = :id_contact', $aParams);
		$aItem = $oStmt ? $oStmt->fetch(\PDO::FETCH_NUM) : null;
		return $aItem && !empty($aItem[0]) === $bDeleted;
	}

	/**
	 * Releases before 1.4.0 stored (int) $etag on a local edit. Such a value does not
	 * tell which server version the edit was based on.
	 */
	private static function isCastEtag(string $sStored, string $sRemote) : bool
	{
		return $sStored !== $sRemote
			&& $sStored === (string) (int) $sStored
			&& $sRemote !== (string) (int) $sRemote;
	}

	/** Comparable content of a vCard, ignoring what differs between two copies of the same data */
	private static function vCardContent(VCard $oVCard) : array
	{
		$aLines = array();
		// Both sides through the stored jCard form
		foreach (\Sabre\VObject\Reader::readJson(\json_encode($oVCard))->children() as $oProperty) {
			if (!\in_array($oProperty->name, ['VERSION', 'PRODID', 'REV', 'UID'])) {
				// Servers may sort the parameters
				\ksort($oProperty->parameters);
				$aLines[] = $oProperty->serialize();
			}
		}
		\sort($aLines);
		return $aLines;
	}

	private function setEtag($mID, string $sEtag, ?int $iChanged = null) : void
	{
		$aParams = array(
			':id_user' => array($this->iUserID, \PDO::PARAM_INT),
			':id_contact' => array($mID, \PDO::PARAM_INT),
			':etag' => array($sEtag, \PDO::PARAM_STR)
		);
		if (null !== $iChanged) {
			$aParams[':changed'] = array($iChanged, \PDO::PARAM_INT);
		}
		$this->prepareAndExecute('UPDATE rainloop_ab_contacts SET etag = :etag'
			. (null === $iChanged ? '' : ', changed = :changed')
			. ' WHERE id_user = :id_user AND id_contact = :id_contact', $aParams);
	}

	/** Every local edit writes a new token; empty when nothing is waiting for export */
	private function getPendingToken($mID) : string
	{
		$oStmt = $this->prepareAndExecute('SELECT prop_value FROM rainloop_ab_properties
			WHERE id_user = :id_user AND id_contact = :id_contact AND prop_type = :prop_type',
			array(
				':id_user' => array($this->iUserID, \PDO::PARAM_INT),
				':id_contact' => array($mID, \PDO::PARAM_INT),
				':prop_type' => array(PropertyType::DAV_PENDING, \PDO::PARAM_INT)
			)
		);
		$aItem = $oStmt ? $oStmt->fetch(\PDO::FETCH_NUM) : null;
		return $aItem ? (string) $aItem[0] : '';
	}

	/** Removes only the given token, never the one of a later edit */
	private function clearPendingToken($mID, string $sToken) : void
	{
		$this->prepareAndExecute('DELETE FROM rainloop_ab_properties
			WHERE id_user = :id_user AND id_contact = :id_contact AND prop_type = :prop_type AND prop_value = :token',
			array(
				':id_user' => array($this->iUserID, \PDO::PARAM_INT),
				':id_contact' => array($mID, \PDO::PARAM_INT),
				':prop_type' => array(PropertyType::DAV_PENDING, \PDO::PARAM_INT),
				':token' => array($sToken, \PDO::PARAM_STR)
			)
		);
	}

	public function Export(string $sType = 'vcf') : bool
	{
		if (1 > $this->iUserID) {
			\SnappyMail\Log::warning('PdoAddressBook', 'Export() invalid $iUserID');
			return false;
		}

		$rCsv = 'csv' === $sType ? \fopen('php://output', 'w') : null;
		$bCsvHeader = true;

		// Export isolated contacts too, even when a new book reuses their UID.
		$aDatabaseSyncData = $this->syncRows();
		if (\count($aDatabaseSyncData)) {
			foreach ($aDatabaseSyncData as $mData) {
				try {
//					if ($mData && isset($mData['id_contact'], $mData['deleted']) && !$mData['deleted']) {
					if (empty($mData['deleted']) && !empty($mData['id_contact'])) {
						$oContact = $this->GetContactByID($mData['id_contact']);
						if ($oContact) {
							if ($rCsv) {
								Utils::VCardToCsv($rCsv, $oContact->vCard, $bCsvHeader);
								$bCsvHeader = false;
							} else {
								echo $oContact->vCard->serialize();
							}
						}
					}
				} catch (\Throwable $oExc) {
					$this->logException($oExc);
				}
			}
		}

		return true;
	}

	public function ContactSave(Contact $oContact) : bool
	{
		// A synchronization must not see the contact without its pending mark
		return $this->atomically(function () use ($oContact) : bool {
			return $this->saveContact($oContact, true);
		});
	}

	/**
	 * Stores many contacts with few transactions, each one is slow.
	 * One contact that can't be stored must not stop the others.
	 */
	public function ImportContacts(iterable $aContacts, int &$iCount, int &$iFailed) : void
	{
		$iOpen = 0;
		$cCommit = function () use (&$iOpen, &$iCount, &$iFailed) {
			try {
				$this->getPDO()->inTransaction() && $this->commit() ? $iCount += $iOpen : $iFailed += $iOpen;
			} catch (\Throwable $oException) {
				$this->logException($oException);
				$this->getPDO()->inTransaction() && $this->rollBack();
				$iFailed += $iOpen;
			}
			$iOpen = 0;
		};
		try {
			foreach ($aContacts as $oContact) {
				$bSaved = false;
				if ($oContact) {
					try {
						$this->getPDO()->inTransaction() || $this->beginTransaction();
						$this->getPDO()->exec('SAVEPOINT import_contact');
						$bSaved = $this->saveContact($oContact, true);
						$this->getPDO()->exec('RELEASE SAVEPOINT import_contact');
					} catch (\Throwable $oException) {
						$bSaved = false;
						$this->logException($oException);
						try {
							$this->getPDO()->exec('ROLLBACK TO SAVEPOINT import_contact');
						} catch (\Throwable $oException) {
							// The database gave up the whole transaction
							$this->logException($oException);
							$this->getPDO()->inTransaction() && $this->rollBack();
							$iFailed += $iOpen;
							$iOpen = 0;
						}
					}
				}
				$bSaved ? ++$iOpen : ++$iFailed;
				100 > $iOpen || $cCommit();
			}
		} finally {
			$cCommit();
		}
	}

	/**
	 * @param bool $bPending false only when the data comes from the CardDAV server
	 */
	private function saveContact(Contact $oContact, bool $bPending) : bool
	{
		if (1 > $this->iUserID) {
			\SnappyMail\Log::warning('PdoAddressBook', 'ContactSave() invalid $iUserID');
			return false;
		}

		$iIdContact = \strlen($oContact->id) && \is_numeric($oContact->id) ? (int) $oContact->id : 0;

		$bUpdate = 0 < $iIdContact;

		$oContact->Changed = \time();
//		$oContact->vCard->REV = \gmdate('Ymd\\THis\\Z', $oContact->Changed);
//		$oContact->REV = \time();

		try {
			// The size of the column, the card itself keeps the complete name
			$sFullName = \mb_substr((string) $oContact->vCard->FN, 0, 255, 'UTF-8');

			$aFreq = array();
			if ($bUpdate) {
				// Writes first: within a transaction SQLite cannot turn a read lock into a write lock under load
				$this->prepareAndExecute('UPDATE rainloop_ab_contacts
					SET id_contact_str = :id_contact_str, display = :display, changed = :changed, etag = :etag
					WHERE id_user = :id_user AND id_contact = :id_contact',
					array(
						':id_user' => array($this->iUserID, \PDO::PARAM_INT),
						':id_contact' => array($iIdContact, \PDO::PARAM_INT),
						':id_contact_str' => array($oContact->IdContactStr, \PDO::PARAM_STR),
						':display' => array($sFullName, \PDO::PARAM_STR),
						':changed' => array($oContact->Changed, \PDO::PARAM_INT),
						':etag' => array($oContact->Etag, \PDO::PARAM_STR)
					)
				);

				$aFreq = $this->getContactFreq($this->iUserID, $iIdContact);

				// clear previous props
				$this->prepareAndExecute(
					'DELETE FROM rainloop_ab_properties WHERE id_user = :id_user AND id_contact = :id_contact',
					array(
						':id_user' => array($this->iUserID, \PDO::PARAM_INT),
						':id_contact' => array($iIdContact, \PDO::PARAM_INT)
					)
				);
			} else {
				$this->prepareAndExecute('INSERT INTO rainloop_ab_contacts
					( id_user,  id_contact_str,  display,  changed,  etag)
					VALUES
					(:id_user, :id_contact_str, :display, :changed, :etag)',
					array(
						':id_user' => array($this->iUserID, \PDO::PARAM_INT),
						':id_contact_str' => array($oContact->IdContactStr, \PDO::PARAM_STR),
						':display' => array($sFullName, \PDO::PARAM_STR),
						':changed' => array($oContact->Changed, \PDO::PARAM_INT),
						':etag' => array($oContact->Etag, \PDO::PARAM_STR)
					)
				);

				$sLast = $this->lastInsertId('rainloop_ab_contacts', 'id_contact');
				if (\is_numeric($sLast) && 0 < (int) $sLast) {
					$iIdContact = (int) $sLast;
					$oContact->id = (string) $iIdContact;
				}
			}

			if (0 < $iIdContact) {
				$aParams = array();
				foreach (Legacy::VCardToProperties($oContact->vCard) as /* @var $oProp Classes\Property */ $oProp) {
					$iFreq = $oProp->Frec;
					if (PropertyType::EMAIl === $oProp->Type && isset($aFreq[$oProp->Value])) {
						$iFreq = $aFreq[$oProp->Value];
					}
					$aParams[] = array(
						':id_contact' => array($iIdContact, \PDO::PARAM_INT),
						':id_user' => array($this->iUserID, \PDO::PARAM_INT),
						':prop_type' => array($oProp->Type, \PDO::PARAM_INT),
						':prop_type_str' => array($oProp->TypeStr, \PDO::PARAM_STR),
						':prop_value' => array($oProp->Value, \PDO::PARAM_STR),
						':prop_value_lower' => array(\mb_strtolower($oProp->Value, 'UTF-8'), \PDO::PARAM_STR),
						':prop_value_custom' => array('', \PDO::PARAM_STR),
						':prop_frec' => array($iFreq, \PDO::PARAM_INT),
					);
				}
				if ($bPending) {
					$sToken = \bin2hex(\random_bytes(8));
					$aParams[] = array(
						':id_contact' => array($iIdContact, \PDO::PARAM_INT),
						':id_user' => array($this->iUserID, \PDO::PARAM_INT),
						':prop_type' => array(PropertyType::DAV_PENDING, \PDO::PARAM_INT),
						':prop_type_str' => array('', \PDO::PARAM_STR),
						':prop_value' => array($sToken, \PDO::PARAM_STR),
						':prop_value_lower' => array($sToken, \PDO::PARAM_STR),
						':prop_value_custom' => array('', \PDO::PARAM_STR),
						':prop_frec' => array(0, \PDO::PARAM_INT),
					);
				}
				if ($aParams) {
					$this->prepareAndExecute('INSERT INTO rainloop_ab_properties '.
						'( id_contact,  id_user,  prop_type,  prop_type_str,  prop_value,  prop_value_lower, prop_value_custom,  prop_frec)'.
						' VALUES '.
						'(:id_contact, :id_user, :prop_type, :prop_type_str, :prop_value, :prop_value_lower, :prop_value_custom, :prop_frec)',
						$aParams,
						true
					);
				}
			}
		}
		catch (\Throwable $oException) {
			throw $oException;
		}

		return 0 < $iIdContact;
	}

	public function DeleteContacts(array $aContactIds) : bool
	{
		if (1 > $this->iUserID) {
			\SnappyMail\Log::warning('PdoAddressBook', 'DeleteContacts() invalid $iUserID');
			return false;
		}

		$aContactIds = \array_filter(\array_map('intval', $aContactIds));

		if (!\count($aContactIds)) {
			return false;
		}

		$sIDs = \implode(',', $aContactIds);

		// Marked and stripped in one step, the mark first
		return $this->atomically(function () use ($sIDs) : bool {
			$this->prepareAndExecute('UPDATE rainloop_ab_contacts SET deleted = 1, changed = :changed '.
				'WHERE id_user = :id_user AND id_contact IN ('.$sIDs.')', array(
				':id_user' => array($this->iUserID, \PDO::PARAM_INT),
				':changed' => array(\time(), \PDO::PARAM_INT)
			));

			$this->prepareAndExecute('DELETE FROM rainloop_ab_properties WHERE id_user = :id_user AND id_contact IN ('.$sIDs.')',
				array(':id_user' => array($this->iUserID, \PDO::PARAM_INT)));

			return true;
		});
	}

	public function DeleteAllContacts(string $sEmail) : bool
	{
		$iUserID = $this->getUserId($sEmail);

		// Global-store account removal must not leave a binding for reused row IDs.
		return $this->withSyncLock(function () use ($iUserID) {
			$file = $this->syncPath($iUserID) . '.json';
			\clearstatcache(true, $file);
			if (\file_exists($file) && !\unlink($file)) {
				return false;
			}
			$aParams = array(':id_user' => array($iUserID, \PDO::PARAM_INT));
			$this->prepareAndExecute('DELETE FROM rainloop_ab_properties WHERE id_user = :id_user', $aParams);
			$this->prepareAndExecute('DELETE FROM rainloop_ab_contacts WHERE id_user = :id_user', $aParams);
			return true;
		}, $iUserID);
	}

	protected function getContactsFromPDO(?\PDOStatement $oStmt) : array
	{
		if ($oStmt) {
			$aFetch = $oStmt->fetchAll(\PDO::FETCH_ASSOC);

			$aContacts = array();
			$aIdContacts = array();
			if (\is_array($aFetch) && \count($aFetch)) {
				foreach ($aFetch as $aItem) {
					$iIdContact = $aItem && isset($aItem['id_contact']) ? (int) $aItem['id_contact'] : 0;
					if (0 < $iIdContact) {
						$oContact = new Contact();
						$oContact->id = (string) $iIdContact;
						$oContact->IdContactStr = (string) $aItem['id_contact_str'];
//						$oContact->Display = (string) $aItem['display'];
						$oContact->Changed = (int) $aItem['changed'];
						// An ETag is an opaque string
						$oContact->Etag = (string) ($aItem['etag'] ?? '');
						if (!empty($aItem['jcard'])) {
							$oContact->setVCard(
								\Sabre\VObject\Reader::readJson($aItem['jcard'])
							);
//							$oContact->vCard->FN = (string) $aItem['display'];
//							$oContact->vCard->REV = \gmdate('Ymd\\THis\\Z', $oContact->Changed);
						} else {
							$aIdContacts[] = $iIdContact;
						}
						$aContacts[$iIdContact] = $oContact;
					}
				}
			}

			unset($aFetch);

			// Build vCards using old RainLoop data (missing jCard)
			if (\count($aIdContacts)) {
				$oStmt->closeCursor();

				$oStmt = $this->prepareAndExecute('SELECT * FROM rainloop_ab_properties
				WHERE id_contact IN ('.\implode(',', $aIdContacts).')
				ORDER BY id_contact ASC');
				if ($oStmt) {
					$aFetch = $oStmt->fetchAll(\PDO::FETCH_ASSOC);
					if (\is_array($aFetch) && \count($aFetch)) {
						$aVCards = array();
						$sUid = $sFirstName = $sLastName = $sMiddleName = $sSuffix = $sPrefix = '';
						$iPrevId = 0;
						foreach ($aFetch as $aItem) {
							if ($aItem && isset($aItem['id_prop'], $aItem['id_contact'], $aItem['prop_type'], $aItem['prop_value'])) {
								$iId = (int) $aItem['id_contact'];
								if (0 < $iId) {
									if ($iPrevId != $iId) {
										if ($iPrevId) {
											$aVCards[$iPrevId]->UID = $sUid ?: \SnappyMail\UUID::generate();
											$aVCards[$iPrevId]->N = array($sLastName, $sFirstName, $sMiddleName, $sPrefix, $sSuffix);
										}
										$sUid = $sFirstName = $sLastName = $sMiddleName = $sSuffix = $sPrefix = '';
										$iPrevId = $iId;
									}
									if (isset($aVCards[$iId])) {
										$oVCard = $aVCards[$iId];
									} else {
										$oVCard = new VCard;
//										$oVCard = $oVCard->convert(VCard::VCARD40);
										$oVCard->VERSION = '4.0';
										$oVCard->PRODID = 'SnappyMail-'.APP_VERSION;
										$aVCards[$iId] = $oVCard;
									}
									$oVCard = $aVCards[$iId];
									$sPropValue = (string) $aItem['prop_value'];
									$aTypes = array();
									if (!empty($aItem['prop_type_str'])) {
										$aTypes = \explode(',', \preg_replace('/[\s]+/', '', $aItem['prop_type_str']));
									}
									switch ((int) $aItem['prop_type'])
									{
										case PropertyType::JCARD:
											break;

										case PropertyType::FULLNAME:
											$oVCard->FN = $sPropValue;
											break;
										case PropertyType::NICK_NAME:
											$oVCard->NICKNAME = $sPropValue;
											break;
										case PropertyType::NOTE:
											$oVCard->NOTE = $sPropValue;
											break;
										case PropertyType::UID:
											$sUid = $sPropValue;
											break;
										case PropertyType::FIRST_NAME:
											$sFirstName = $sPropValue;
											break;
										case PropertyType::LAST_NAME:
											$sLastName = $sPropValue;
											break;
										case PropertyType::MIDDLE_NAME:
											$sMiddleName = $sPropValue;
											break;
										case PropertyType::NAME_SUFFIX:
											$sSuffix = $sPropValue;
											break;
										case PropertyType::NAME_PREFIX:
											$sPrefix = $sPropValue;
											break;

										case PropertyType::EMAIl:
											$oVCard->add('EMAIL', $sPropValue, \is_array($aTypes) && \count($aTypes) ? array('TYPE' => $aTypes) : null);
											break;

										case PropertyType::WEB_PAGE:
											$oVCard->add('URL', $sPropValue, \is_array($aTypes) && \count($aTypes) ? array('TYPE' => $aTypes) : null);
											break;

										case PropertyType::PHONE:
											$oVCard->add('TEL', $sPropValue, \is_array($aTypes) && \count($aTypes) ? array('TYPE' => $aTypes) : null);
											break;
									}
								}
							}
						}
						if ($iPrevId) {
							$aVCards[$iPrevId]->UID = $sUid ?: \SnappyMail\UUID::generate();
							$aVCards[$iPrevId]->N = array($sLastName, $sFirstName, $sMiddleName, $sPrefix, $sSuffix);
						}

						foreach ($aVCards as $iId => $oVCard) {
							$oVCard->REV = \gmdate('Ymd\\THis\\Z', $aContacts[$iId]->Changed);
							$aContacts[$iId]->setVCard($oVCard);
						}
					}

					unset($aFetch);
				}
			}

			return \array_values($aContacts);
		}

		return [];
	}

	public function GetContacts(int $iOffset = 0, int $iLimit = 20, string $sSearch = '', int &$iResultCount = 0) : array
	{
		if (1 > $this->iUserID) {
			return [];
		}

		$aSearchIds = array();

		if (\strlen($sSearch)) {
			$sLowerSearch = $this->specialConvertSearchValueLower($sSearch, '=');

			$sSearchTypes = \implode(',', static::$aSearchInFields);
			// PropertyType::PHONE, PropertyType::WEB_PAGE

			$sSql = 'SELECT DISTINCT id_contact FROM rainloop_ab_properties '.
				'WHERE (id_user = :id_user) AND prop_type IN ('.$sSearchTypes.') AND ('.
				'prop_value LIKE :search ESCAPE \'=\''.
(\strlen($sLowerSearch) ? ' OR (prop_value_lower <> \'\' AND ' . $this->foldColumn('prop_value_lower') . ' LIKE :search_lower ESCAPE \'=\')' : '').
				')';

			$aParams = array(
				':id_user' => array($this->iUserID, \PDO::PARAM_INT),
				':search' => array($this->specialConvertSearchValue($sSearch, '='), \PDO::PARAM_STR)
			);

			if (\strlen($sLowerSearch)) {
				$aParams[':search_lower'] = array($sLowerSearch, \PDO::PARAM_STR);
			}

			$oStmt = $this->prepareAndExecute($sSql, $aParams, false, true);
			if ($oStmt) {
				while ($aItem = $oStmt->fetch(\PDO::FETCH_NUM)) {
					if (0 < $aItem[0]) {
						$aSearchIds[] = (int) $aItem[0];
					}
				}
				$iResultCount = \count($aSearchIds);
			}
		} else {
			$oStmt = $this->prepareAndExecute(
				'SELECT COUNT(*) FROM rainloop_ab_contacts WHERE deleted = 0 AND id_user = :id_user',
				[':id_user' => array($this->iUserID, \PDO::PARAM_INT)]
			);
			if ($oStmt && $aItem = $oStmt->fetch(\PDO::FETCH_NUM)) {
				$iResultCount = (int) $aItem[0];
			}
		}

		if (0 < $iResultCount) {
			$sSql = 'SELECT
				c.id_contact,
				c.id_contact_str,
				c.display,
				c.changed,
				c.etag,
				p.prop_value as jcard
			FROM rainloop_ab_contacts AS c
			LEFT JOIN rainloop_ab_properties AS p ON (p.id_contact = c.id_contact AND p.id_user = c.id_user AND p.prop_type = :prop_type)
			WHERE c.deleted = 0 AND c.id_user = :id_user';
			if (\count($aSearchIds)) {
				$sSql .= ' AND c.id_contact IN ('.\implode(',', $aSearchIds).')';
			}
			$sSql .= ' ORDER BY ' . $this->foldColumn('display') . ' ASC, display ASC LIMIT :limit OFFSET :offset';

			$aParams = array(
				':id_user' => array($this->iUserID, \PDO::PARAM_INT),
				':prop_type' => array(PropertyType::JCARD, \PDO::PARAM_INT),
				':limit' => array($iLimit, \PDO::PARAM_INT),
				':offset' => array($iOffset, \PDO::PARAM_INT)
			);

			return $this->getContactsFromPDO(
				$this->prepareAndExecute($sSql, $aParams)
			);
		}

		return [];
	}

	/**
	 * @param mixed $mID
	 */
	public function GetContactByEmail(string $sEmail) : ?Contact
	{
		$sLowerSearch = $this->specialConvertSearchValueLower($sEmail);

		$sSql = 'SELECT
			DISTINCT id_contact
		FROM rainloop_ab_properties
		WHERE id_user = :id_user
		 AND prop_type = '.PropertyType::JCARD.'
		 AND ('.
			'prop_value LIKE :search ESCAPE \'=\''
				. (\strlen($sLowerSearch) ? ' OR (prop_value_lower <> \'\' AND ' . $this->foldColumn('prop_value_lower') . ' LIKE :search_lower ESCAPE \'=\')' : '').
			')';
		$aParams = array(
			':id_user' => array($this->iUserID, \PDO::PARAM_INT),
			':search' => array($this->specialConvertSearchValue($sEmail, '='), \PDO::PARAM_STR)
		);
		if (\strlen($sLowerSearch)) {
			$aParams[':search_lower'] = array($sLowerSearch, \PDO::PARAM_STR);
		}

		$oContact = null;
		$iIdContact = 0;

		$aContacts = $this->getContactsFromPDO(
			$this->prepareAndExecute($sSql, $aParams)
		);

		return $aContacts ? $aContacts[0] : null;
	}

	/**
	 * @param mixed $mID
	 */
	public function GetContactByID($mID, bool $bIsStrID = false) : ?Contact
	{
		$mID = \trim($mID);

		$sSql = 'SELECT
			c.id_contact,
			c.id_contact_str,
			c.display,
			c.changed,
			c.etag,
			p.prop_value as jcard
		FROM rainloop_ab_contacts AS c
		LEFT JOIN rainloop_ab_properties AS p ON (p.id_contact = c.id_contact AND p.id_user = c.id_user AND p.prop_type = :prop_type)
		WHERE c.id_user = :id_user AND c.deleted = 0';

		$aParams = array(
			':id_user' => array($this->iUserID, \PDO::PARAM_INT),
			':prop_type' => array(PropertyType::JCARD, \PDO::PARAM_INT)
		);

		if ($bIsStrID) {
			$sSql .= ' AND c.id_contact_str = :id_contact_str';
			$aParams[':id_contact_str'] = array($mID, \PDO::PARAM_STR);
		} else {
			$sSql .= ' AND c.id_contact = :id_contact';
			$aParams[':id_contact'] = array($mID, \PDO::PARAM_INT);
		}

		$sSql .= ' LIMIT 1';

		$oContact = null;
		$iIdContact = 0;

		$aContacts = $this->getContactsFromPDO(
			$this->prepareAndExecute($sSql, $aParams)
		);

		return $aContacts ? $aContacts[0] : null;
	}

	/**
	 * @throws \ValueError
	 */
	public function GetSuggestions(string $sSearch, int $iLimit = 20) : array
	{
		if (1 > $this->iUserID) {
			return [];
		}

		$sSearch = \trim($sSearch);
		if (!\strlen($sSearch)) {
			throw new \ValueError('Empty Search argument');
		}

		$sTypes = \implode(',', static::$aSearchInFields);

		$sLowerSearch = $this->specialConvertSearchValueLower($sSearch);

		$sSql = 'SELECT id_contact, id_prop, prop_type, prop_value FROM rainloop_ab_properties '.
			'WHERE (id_user = :id_user) AND prop_type IN ('.$sTypes.') AND ('.
			'prop_value LIKE :search ESCAPE \'=\''.
(\strlen($sLowerSearch) ? ' OR (prop_value_lower <> \'\' AND ' . $this->foldColumn('prop_value_lower') . ' LIKE :search_lower ESCAPE \'=\')' : '').
			')'
		;

		$aParams = array(
			':id_user' => array($this->iUserID, \PDO::PARAM_INT),
			':limit' => array($iLimit, \PDO::PARAM_INT),
			':search' => array($this->specialConvertSearchValue($sSearch, '='), \PDO::PARAM_STR)
		);

		if (\strlen($sLowerSearch)) {
			$aParams[':search_lower'] = array($sLowerSearch, \PDO::PARAM_STR);
		}

		$sSql .= ' ORDER BY prop_frec DESC';
		$sSql .= ' LIMIT :limit';

		$aResult = array();

		$oStmt = $this->prepareAndExecute($sSql, $aParams);
		if ($oStmt) {
			$aIdContacts = array();
			$aIdProps = array();
			$aContactAllAccess = array();

			$aFetch = $oStmt->fetchAll(\PDO::FETCH_ASSOC);
			if (\is_array($aFetch) && \count($aFetch)) {
				foreach ($aFetch as $aItem) {
					$iIdContact = $aItem && isset($aItem['id_contact']) ? (int) $aItem['id_contact'] : 0;
					$iIdProp = $aItem && isset($aItem['id_prop']) ? (int) $aItem['id_prop'] : 0;
					$iType = $aItem && isset($aItem['prop_type']) ? (int) $aItem['prop_type'] : 0;

					if (0 < $iIdContact && 0 < $iIdProp) {
						$aIdContacts[$iIdContact] = $iIdContact;
						$aIdProps[$iIdProp] = $iIdProp;

						if (\in_array($iType, array(PropertyType::FULLNAME, PropertyType::LAST_NAME, PropertyType::FIRST_NAME, PropertyType::NICK_NAME))) {
							if (!isset($aContactAllAccess[$iIdContact])) {
								$aContactAllAccess[$iIdContact] = array();
							}

							$aContactAllAccess[$iIdContact][] = $iType;
						}
					}
				}
			}

			unset($aFetch);

			$aIdContacts = \array_values($aIdContacts);
			if (\count($aIdContacts)) {
				$oStmt->closeCursor();

				$sTypes = \implode(',', static::$aSearchInFields);

				$sSql = 'SELECT id_prop, id_contact, prop_type, prop_value FROM rainloop_ab_properties '.
					'WHERE prop_type IN ('.$sTypes.') AND id_contact IN ('.\implode(',', $aIdContacts).')';

				$oStmt = $this->prepareAndExecute($sSql);
				if ($oStmt) {
					$aFetch = $oStmt->fetchAll(\PDO::FETCH_ASSOC);
					if (\is_array($aFetch) && \count($aFetch)) {
						$aNames = array();
						$aFullNames = array();
						$aEmails = array();

						foreach ($aFetch as $aItem) {
							if ($aItem && isset($aItem['id_prop'], $aItem['id_contact'], $aItem['prop_type'], $aItem['prop_value'])) {
								$iIdContact = (int) $aItem['id_contact'];
								$iIdProp = (int) $aItem['id_prop'];
								$iType = (int) $aItem['prop_type'];

								if (PropertyType::NICK_NAME === $iType) {
									$aNicks[$iIdContact] = $aItem['prop_value'];
								}
								else if (PropertyType::FULLNAME === $iType) {
									$aFullNames[$iIdContact] = $aItem['prop_value'];
								}
								else if (\in_array($iType, array(PropertyType::LAST_NAME, PropertyType::FIRST_NAME))) {
									if (!isset($aNames[$iIdContact])) {
										$aNames[$iIdContact] = array('', '');
									}

									$aNames[$iIdContact][PropertyType::FIRST_NAME === $iType ? 0 : 1] = $aItem['prop_value'];
								}
								else if ((isset($aIdProps[$iIdProp]) || isset($aContactAllAccess[$iIdContact])) &&
									PropertyType::EMAIl === $iType) {
									if (!isset($aEmails[$iIdContact])) {
										$aEmails[$iIdContact] = array();
									}

									$aEmails[$iIdContact][] = $aItem['prop_value'];
								}
							}
						}

						foreach ($aEmails as $iId => $aItems) {
							if (isset($aContactAllAccess[$iId])) {
								$bName = \in_array(PropertyType::FULLNAME, $aContactAllAccess[$iId]) || \in_array(PropertyType::FIRST_NAME, $aContactAllAccess[$iId]) || \in_array(PropertyType::LAST_NAME, $aContactAllAccess[$iId]);
								$bNick = \in_array(PropertyType::NICK_NAME, $aContactAllAccess[$iId]);

								$aNameItem = isset($aNames[$iId]) && \is_array($aNames[$iId]) ? $aNames[$iId] : array('', '');
								$sNameItem = \trim($aNameItem[0].' '.$aNameItem[1]) ?: ($aFullNames[$iId] ?? '');

								$sNickItem = isset($aNicks[$iId]) ? $aNicks[$iId] : '';

								foreach ($aItems as $sEmail) {
									if ($sEmail) {
										if ($bName) {
											$aResult[] = array($sEmail, $sNameItem);
										}
										else if ($bNick) {
											$aResult[] = array($sEmail, $sNickItem);
										}
										else {
											$aResult[] = array($sEmail, '');
										}
									}
								}
							}
							else {
								$aNameItem = isset($aNames[$iId]) && \is_array($aNames[$iId]) ? $aNames[$iId] : array('', '');
								$sNameItem = \trim($aNameItem[0].' '.$aNameItem[1]) ?: ($aFullNames[$iId] ?? '');
								if (0 === \strlen($sNameItem)) {
									$sNameItem = isset($aNicks[$iId]) ? $aNicks[$iId] : '';
								}

								foreach ($aItems as $sEmail) {
									$aResult[] = array($sEmail, $sNameItem);
								}
							}
						}
					}

					unset($aFetch);

					if ($iLimit < \count($aResult)) {
						$aResult = \array_slice($aResult, 0, $iLimit);
					}

					return $aResult;
				}
			}
		}

		return array();
	}

	/**
	 * @throws \ValueError
	 */
	public function IncFrec(array $aEmails, bool $bCreateAuto = true) : bool
	{
		if (1 > $this->iUserID) {
			return false;
		}

		$self = $this;
		$aEmailsObjects = \array_map(function ($mItem) {
			$oResult = null;
			try {
				$oResult = \MailSo\Mime\Email::Parse(\trim($mItem));
			}
			catch (\Throwable $oException) {
				unset($oException);
			}
			return $oResult;
		}, $aEmails);

		$aEmailsObjects = \array_filter($aEmailsObjects, function ($oItem) {
			return !!$oItem;
		});

		if (!\count($aEmailsObjects)) {
			throw new \ValueError('Empty Emails argument');
		}

		$aExists = array();
		$aEmailsToCreate = array();
		$aEmailsToUpdate = array();

		if ($bCreateAuto) {
			$sSql = 'SELECT prop_value FROM rainloop_ab_properties WHERE id_user = :id_user AND prop_type = :prop_type';
			$oStmt = $this->prepareAndExecute($sSql, array(
				':id_user' => array($this->iUserID, \PDO::PARAM_INT),
				':prop_type' => array(PropertyType::EMAIl, \PDO::PARAM_INT)
			));

			if ($oStmt) {
				$aFetch = $oStmt->fetchAll(\PDO::FETCH_ASSOC);
				if (\is_array($aFetch) && \count($aFetch)) {
					foreach ($aFetch as $aItem) {
						if ($aItem && !empty($aItem['prop_value'])) {
							$aExists[] = \mb_strtolower(\trim($aItem['prop_value']));
						}
					}
				}
			}

			$aEmailsToCreate = \array_filter($aEmailsObjects, function ($oItem) use ($aExists, &$aEmailsToUpdate) {
				if ($oItem) {
					$sEmail = \trim($oItem->GetEmail(true));
					if (\strlen($sEmail)) {
						$aEmailsToUpdate[] = $sEmail;
						return !\in_array($sEmail, $aExists);
					}
				}
				return false;
			});
		} else {
			foreach ($aEmailsObjects as $oItem) {
				if ($oItem) {
					$sEmailUpdate = \trim($oItem->GetEmail(true));
					if (\strlen($sEmailUpdate)) {
						$aEmailsToUpdate[] = $sEmailUpdate;
					}
				}
			}
		}

		unset($aEmails, $aEmailsObjects);

		if (\count($aEmailsToCreate)) {
			foreach ($aEmailsToCreate as $oEmail) {
				$oVCard = new VCard;
				$bValid = false;
				if ('' !== \trim($oEmail->GetEmail())) {
					$oVCard->add('EMAIL', \trim($oEmail->GetEmail(true)));
					$bValid = true;
				}
				if ('' !== \trim($oEmail->GetDisplayName())) {
					$sFirst = $sLast = '';
					$sFullName = \trim($oEmail->GetDisplayName());
					$aNames = \explode(',', $sFullName);
					if (2 === \count($aNames) && !\preg_match('/^\s*(?:$|(?:inc|ltd|llc|corp|co|gmbh|ag|kg|jr|sr|ph\.?d|m\.?[ad]|esq)\b)/i', $aNames[1])) {
						// "Last name, first name", as Exchange writes it
						[$sLast, $sFirst] = \array_map('trim', $aNames);
					} else if (1 < \count($aNames)) {
						$sFirst = $sFullName;
					} else if (false !== \strpos($sFullName, ' ')) {
						$aNames = \explode(' ', $sFullName, 2);
						$sFirst = isset($aNames[0]) ? $aNames[0] : '';
						$sLast = isset($aNames[1]) ? $aNames[1] : '';
					} else {
						$sFirst = $sFullName;
					}
					if (\strlen($sFirst) || \strlen($sLast)) {
						$oVCard->N = array($sLast, $sFirst, '', '', '');
						$oVCard->FN = $sFullName;
						$bValid = true;
					}
				}
				if ($bValid) {
					$oContact = new Contact();
					$oContact->setVCard($oVCard);
					$this->ContactSave($oContact);
				}
			}
		}

		$sSql = 'UPDATE rainloop_ab_properties SET prop_frec = prop_frec + 1 WHERE id_user = :id_user AND prop_type = :prop_type';

		$aEmailsQuoted = \array_map(function ($mItem) use ($self) {
			return $self->quoteValue($mItem);
		}, $aEmailsToUpdate);

		if (1 === \count($aEmailsQuoted)) {
			$sSql .= ' AND prop_value = '.$aEmailsQuoted[0];
		} else {
			$sSql .= ' AND prop_value IN ('.\implode(',', $aEmailsQuoted).')';
		}

		return !!$this->prepareAndExecute($sSql, array(
			':id_user' => array($this->iUserID, \PDO::PARAM_INT),
			':prop_type' => array(PropertyType::EMAIl, \PDO::PARAM_INT)
		));
	}

	public function Test() : string
	{
		$sResult = '';
		try {
			$this->SyncDatabase();
			if (0 >= $this->getVersion($this->settings->driver.'-ab-version')) {
				$sResult = 'Unknown database error';
			}
		}
		catch (\Throwable $oException) {
			$sResult = $oException->getMessage();
			if (!empty($sResult) && !\MailSo\Base\Utils::IsAscii($sResult) && !\MailSo\Base\Utils::IsUtf8($sResult)) {
				$sResult = \mb_convert_encoding($sResult, 'UTF-8', 'ISO-8859-1');
			}

			if (!\is_string($sResult) || empty($sResult)) {
				$sResult = 'Unknown database error';
			}
		}

		return $sResult;
	}

	private function SyncDatabase() : bool
	{
		static $mCache = null;
		if (null !== $mCache) {
			return $mCache;
		}

		$mCache = false;
		switch ($this->settings->driver) {
			case 'mysql':
			case 'pgsql':
			case 'sqlite':
				// Two first requests at the same time must not both create the tables
				$rLock = @\fopen(APP_PRIVATE_DATA . 'contacts-schema.lock', 'c');
				$rLock && \flock($rLock, LOCK_EX);
				try {
					$mCache = $this->dataBaseUpgrade(
						$this->settings->driver.'-ab-version',
						PdoSchema::getForDbType($this->settings->driver)
					);
				} finally {
					$rLock && \fclose($rLock);
				}
				break;
		}

		return $mCache;
	}

	private function getContactFreq(int $iUserID, int $iIdContact) : array
	{
		$aResult = array();

		$sSql = 'SELECT prop_value, prop_frec FROM rainloop_ab_properties WHERE id_user = :id_user AND id_contact = :id_contact AND prop_type = :type';
		$aParams = array(
			':id_user' => array($iUserID, \PDO::PARAM_INT),
			':id_contact' => array($iIdContact, \PDO::PARAM_INT),
			':type' => array(PropertyType::EMAIl, \PDO::PARAM_INT)
		);

		$oStmt = $this->prepareAndExecute($sSql, $aParams);
		if ($oStmt) {
			$aFetch = $oStmt->fetchAll(\PDO::FETCH_ASSOC);
			if (\is_array($aFetch)) {
				foreach ($aFetch as $aItem) {
					if ($aItem && !empty($aItem['prop_value']) && !empty($aItem['prop_frec'])) {
						$aResult[$aItem['prop_value']] = (int) $aItem['prop_frec'];
					}
				}
			}
		}

		return $aResult;
	}

	private function specialConvertSearchValue(string $sSearch, string $sEscapeSign = '=') : string
	{
		return '%'.\str_replace(array($sEscapeSign, '_', '%'),
			array($sEscapeSign.$sEscapeSign, $sEscapeSign.'_', $sEscapeSign.'%'), $sSearch).'%';
	}

	private function specialConvertSearchValueLower(string $sSearch, string $sEscapeSign = '=') : string
	{
		return '%'.\str_replace(array($sEscapeSign, '_', '%'),
			array($sEscapeSign.$sEscapeSign, $sEscapeSign.'_', $sEscapeSign.'%'),
				// Like the column it is compared with
				'' === $this->foldColumn('') ? (string) \mb_strtolower($sSearch) : static::foldText($sSearch)).'%';
	}

	protected function getPdoSettings() : \RainLoop\Pdo\Settings
	{
		$sSslCa = $this->settings->sslCa;
		if ($sSslCa && !\is_file($sSslCa)) {
			$sFile = \APP_PRIVATE_DATA . 'configs/contacts_mysql_ssl_ca.pem';
//			$sSslCa = (\is_file($sFile) || \file_put_contents($sFile, $sSslCa)) ? $sFile : '';
			$this->settings->sslCa = \file_put_contents($sFile, $sSslCa) ? $sFile : '';
		}
		return $this->settings;
	}

	/**
	 * @throws \ValueError
	 */
	protected function getUserId(string $sEmail, bool $bSkipInsert = false, bool $bCache = true) : int
	{
		static $aCache = array();

		$sEmail = \SnappyMail\IDN::emailToAscii(\trim($sEmail));
		if (empty($sEmail)) {
			throw new \ValueError('Empty Email argument');
		}

		if ($bCache && isset($aCache[$sEmail])) {
			return $aCache[$sEmail];
		}

		$this->SyncDatabase();

		$oStmt = $this->prepareAndExecute('SELECT id_user FROM rainloop_users WHERE rl_email = :rl_email',
			array(
				':rl_email' => array($sEmail, \PDO::PARAM_STR)
			)
		);

		$mRow = $oStmt->fetch(\PDO::FETCH_ASSOC);
		if ($mRow && isset($mRow['id_user']) && \is_numeric($mRow['id_user'])) {
			$iResult = (int) $mRow['id_user'];
			if (0 >= $iResult) {
				throw new \Exception('id_user <= 0');
			}
			if ($bCache) {
				$aCache[$sEmail] = $iResult;
			}
			return $iResult;
		}

		if (!$bSkipInsert) {
			$oStmt->closeCursor();
			try {
				$oStmt = $this->prepareAndExecute('INSERT INTO rainloop_users (rl_email) VALUES (:rl_email)',
					array(':rl_email' => array($sEmail, \PDO::PARAM_STR))
				);
			} catch (\PDOException $oException) {
				// Another request was faster, or there is no such row and the next call reports it
				$this->logException($oException);
			}
			return $this->getUserId($sEmail, true);
		}

		throw new \Exception('id_user = 0');
	}

}
