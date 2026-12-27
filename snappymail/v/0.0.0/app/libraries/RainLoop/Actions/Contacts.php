<?php

namespace RainLoop\Actions;

use RainLoop\Enumerations\Capa;

trait Contacts
{
	/**
	 * @var \RainLoop\Providers\AddressBook
	 */
	protected $oAddressBookProvider = null;

	public function AddressBookProvider(?\RainLoop\Model\Account $oAccount = null): \RainLoop\Providers\AddressBook
	{
		if (null === $this->oAddressBookProvider) {
			$oDriver = null;
			try {
//				if ($this->oConfig->Get('contacts', 'enable', false)) {
				if ($this->GetCapa(Capa::CONTACTS)) {
					$oDriver = $this->fabrica('address-book');
				}
				if ($oAccount && $oDriver) {
					$oDriver->SetEmail($this->GetMainEmail($oAccount));
					if ($this->contactsSyncAllowed()) {
						$oDriver->setDAVClientConfig($this->getContactsSyncData($oAccount),
							$this->Config()->Get('contacts', 'dav_allowed_origins', ''));
					}
				}
			} catch (\Throwable $e) {
				\SnappyMail\LOG::error('AddressBook', $e->getMessage()."\n".$e->getTraceAsString());
				$oDriver = null;
//				$oDriver = new \RainLoop\Providers\AddressBook\PdoAddressBook();
			}
			$this->oAddressBookProvider = new \RainLoop\Providers\AddressBook($oDriver);
			$this->oAddressBookProvider->SetLogger($this->oLogger);
		}

		return $this->oAddressBookProvider;
	}

	public function DoSaveContactsSyncData() : array
	{
		$oAccount = $this->getAccountFromToken();
		if (!$this->contactsSyncAllowed()) {
			return $this->FalseResponse();
		}

		$iMode = \intval($this->GetActionParam('Mode', '0'));
		$sUrl = $this->GetActionParam('Url', '');
		if ($iMode && '' !== $sUrl && !\RainLoop\Providers\AddressBook\DavOriginPolicy::allows(
			$sUrl, $this->Config()->Get('contacts', 'dav_allowed_origins', ''))) {
			return $this->DefaultResponse(false, ['error' => 'origin']);
		}
		$oAddressBookProvider = $this->AddressBookProvider($oAccount);
		if (!$oAddressBookProvider || !$oAddressBookProvider->IsActive()) {
			return $this->FalseResponse();
		}

		$sUser = $this->GetActionParam('User', '');
		$bResult = $oAddressBookProvider->saveSyncSettings($iMode ? $sUrl : '', $sUser, function () use ($oAccount, $iMode, $sUrl, $sUser) {
			$sPassword = $this->GetActionParam('Password', '');
			$mData = $this->getContactsSyncData($oAccount);

			return $this->setContactsSyncData($oAccount, array(
				'Mode' => $iMode,
				'User' => $sUser,
				'Password' => static::APP_DUMMY === $sPassword
					? (isset($mData['Password']) ? $mData['Password'] : '')
					: $sPassword,
				'Url' => $sUrl
			));
		});

		return $this->DefaultResponse($bResult);
	}

	public function DoContactsSync() : array
	{
		$oAccount = $this->getAccountFromToken();
		if (!$this->contactsSyncAllowed()) {
			throw new \RainLoop\Exceptions\ClientException(
				\RainLoop\Notifications::ContactsSyncError,
				null,
				'Contacts synchronization is disabled'
			);
		}
		$oAddressBookProvider = $this->AddressBookProvider($oAccount);
		if (!$oAddressBookProvider) {
			throw new \RainLoop\Exceptions\ClientException(\RainLoop\Notifications::ContactsSyncError, null, 'No AddressBookProvider');
		}
		\ignore_user_abort(true);
		\SnappyMail\HTTP\Stream::start(/*$binary = false*/);
		\SnappyMail\HTTP\Stream::JSON(['messsage'=>'start']);
		if (!$oAddressBookProvider->Sync(
			fn() => $this->getContactsSyncData($oAccount),
			$this->GetActionParam('ConfirmBook', '')
		)) {
			throw new \RainLoop\Exceptions\ClientException(\RainLoop\Notifications::ContactsSyncError, null, 'AddressBookProvider->Sync() failed');
		}
		return $this->TrueResponse();
	}

	protected function contactsSyncAllowed() : bool
	{
		return (bool) $this->Config()->Get('contacts', 'allow_sync', false);
	}

	public function DoContacts() : array
	{
		$oAccount = $this->getAccountFromToken();

		$sSearch = \trim($this->GetActionParam('Search', ''));
		$iOffset = (int) $this->GetActionParam('Offset', 0);
		$iLimit = (int) $this->GetActionParam('Limit', 20);
		$iOffset = 0 > $iOffset ? 0 : $iOffset;
		$iLimit = 0 > $iLimit ? 20 : $iLimit;

		$iResultCount = 0;
		$mResult = array();

		$oAbp = $this->AddressBookProvider($oAccount);
		if ($oAbp->IsActive()) {
			$iResultCount = 0;
			$mResult = $oAbp->GetContacts($iOffset, $iLimit, $sSearch, $iResultCount);
		}

		return $this->DefaultResponse(array(
			'Offset' => $iOffset,
			'Limit' => $iLimit,
			'Count' => $iResultCount,
			'Search' => $sSearch,
			'List' => $mResult
		));
	}

	public function DoContactsDelete() : array
	{
		$oAccount = $this->getAccountFromToken();
		$aUids = \explode(',', (string) $this->GetActionParam('uids', ''));

		$aFilteredUids = \array_filter(\array_map('intval', $aUids));

		$bResult = false;
		if (\count($aFilteredUids) && $this->AddressBookProvider($oAccount)->IsActive()) {
			$bResult = $this->AddressBookProvider($oAccount)->DeleteContacts($aFilteredUids);
		}

		return $this->DefaultResponse($bResult);
	}

	public function DoContactSave() : array
	{
		$oAccount = $this->getAccountFromToken();

		$bResult = $bKeptBoth = false;
		$oContact = null;

		if ($this->HasActionParam('uid') && $this->HasActionParam('jCard')) {
			$oAddressBookProvider = $this->AddressBookProvider($oAccount);
			if ($oAddressBookProvider && $oAddressBookProvider->IsActive()) {
				$vCard = \Sabre\VObject\Reader::readJson($this->GetActionParam('jCard'));
				if ($vCard && $vCard instanceof \Sabre\VObject\Component\VCard) {
					$vCard->REV = \gmdate('Ymd\\THis\\Z');
					$vCard->PRODID = 'SnappyMail-'.APP_VERSION;
					$sUid = \trim($this->GetActionParam('uid'));
					$oContact = $sUid ? $oAddressBookProvider->GetContactByID($sUid) : null;
					$sVersion = $this->GetActionParam('version', '');
					if ($oContact && $sVersion && $sVersion !== $oContact->version()) {
						// Changed since the form was opened, by a synchronization or in another window
						$bKeptBoth = true;
						$oContact = null;
						$vCard->UID = \SnappyMail\UUID::generate();
					}
					if ($oContact && !empty((string) $oContact->vCard->UID)) {
						// Never changes, a form that created the contact does not know it
						$vCard->UID = (string) $oContact->vCard->UID;
					}
					if (!$oContact) {
						$oContact = new \RainLoop\Providers\AddressBook\Classes\Contact();
					}
					$oContact->setVCard($vCard);
					$bResult = $oAddressBookProvider->ContactSave($oContact);
					$oContact = $bResult ? $oAddressBookProvider->GetContactByID($oContact->id) : null;
				}
			}
		}

		return $this->DefaultResponse(array(
			'ResultID' => $oContact ? $oContact->id : '',
			'Result' => $bResult,
			'version' => $oContact ? $oContact->version() : '',
			'keptBoth' => $bResult && $bKeptBoth
		));
	}

	public function UploadContacts(?array $aFile, int $iError) : array
	{
		$oAccount = $this->getAccountFromToken();

		$mResponse = false;

		if ($oAccount && UPLOAD_ERR_OK === $iError && \is_array($aFile)) {
			$sSavedName = 'upload-post-'.\md5($aFile['name'].$aFile['tmp_name']);
			if (!$this->FilesProvider()->MoveUploadedFile($oAccount, $sSavedName, $aFile['tmp_name'])) {
				$iError = \RainLoop\Enumerations\UploadError::ON_SAVING;
			} else {
				$mData = $this->FilesProvider()->GetFile($oAccount, $sSavedName);
				if ($mData) {
					$sFileStart = \fread($mData, 8192);
					\rewind($mData);
					if (false !== $sFileStart) {
						if (\str_contains($sFileStart, "\r") && !\str_contains($sFileStart, "\n")) {
							// Line endings of old Macintosh programs
							$rLines = \fopen('php://temp', 'w+');
							\fwrite($rLines, \str_replace("\r", "\n", \stream_get_contents($mData)));
							\rewind($rLines);
							\fclose($mData);
							$mData = $rLines;
						}
						$sFileStart = \trim(\substr($sFileStart, 0, 128));
						if (false !== \strpos($sFileStart, 'BEGIN:VCARD')) {
							$mResponse = $this->importContactsFromVcfFile($oAccount, $mData);
						} else if (\preg_match('/[,;\t]/', $sFileStart)) {
							$mResponse = $this->importContactsFromCsvFile($oAccount, $mData);
						}
					}
				}

				if (\is_resource($mData)) {
					\fclose($mData);
				}

				unset($mData);
				$this->FilesProvider()->Clear($oAccount, $sSavedName);
			}
		}

		if (UPLOAD_ERR_OK !== $iError) {
			$iClientError = 0;
			$sError = \RainLoop\Enumerations\UploadError::getUserMessage($iError, $iClientError);
			if (!empty($sError)) {
				return $this->FalseResponse($iClientError, $sError);
			}
		}

		return $this->DefaultResponse($mResponse, [
			'importFailed' => $this->iContactsImportFailed,
			'importWithoutAddresses' => $mResponse && !$this->bContactsImportReachable
		]);
	}

	public function setContactsSyncData(\RainLoop\Model\Account $oAccount, array $aData) : bool
	{
		if (!$this->contactsSyncAllowed()) {
			return false;
		}

		if (!isset($aData['Mode'])) {
			$aData['Mode'] = empty($aData['Enable']) ? 0 : 1;
		}
//		$oAccount = $this->getAccountFromToken();
		$oMainAccount = $this->getMainAccountFromToken();
		if ($aData['Password']) {
			$aData['Password'] = \SnappyMail\Crypt::EncryptToJSON($aData['Password'], $oMainAccount->CryptKey());
		}
		$aData['PasswordHMAC'] = $aData['Password'] ? \hash_hmac('sha1', $aData['Password'], $oMainAccount->CryptKey()) : null;
		return $this->StorageProvider()->Put(
			$oAccount,
			\RainLoop\Providers\Storage\Enumerations\StorageType::CONFIG,
			'contacts_sync',
			\json_encode($aData)
		);
	}

	protected function getContactsSyncData(\RainLoop\Model\Account $oAccount) : ?array
	{
		if (!$this->contactsSyncAllowed()) {
			return null;
		}

//		$oAccount = $this->getAccountFromToken();
		$sData = $this->StorageProvider()->Get($oAccount,
			\RainLoop\Providers\Storage\Enumerations\StorageType::CONFIG,
			'contacts_sync'
		);
		if (!empty($sData)) {
			$aData = \json_decode($sData, true);
			if ($aData) {
				if ($aData['Password']) {
					$oMainAccount = $this->getMainAccountFromToken();
					// Verify oAccount password hasn't changed so that Password can be decrypted
					if ($aData['PasswordHMAC'] !== \hash_hmac('sha1', $aData['Password'], $oMainAccount->CryptKey())) {
						// Failed
						$aData['Password'] = null;
					} else {
						// Success
						$aData['Password'] = \SnappyMail\Crypt::DecryptFromJSON(
							$aData['Password'],
							$oMainAccount->CryptKey()
						);
					}
				}
				if (!isset($aData['Mode'])) {
					$aData['Mode'] = empty($aData['Enable']) ? 0 : 1;
				}
				return $aData;
			}

			return \SnappyMail\Upgrade::ConvertInsecureContactsSync($this, $oAccount);
		}
		return null;
	}

	public function RawContactsVcf() : bool
	{
		$oAccount = $this->getAccountFromToken();

		\header('Content-Type: text/x-vcard; charset=UTF-8');
		\header('Content-Disposition: attachment; filename="contacts.vcf"');
		\header('Accept-Ranges: none');
		\header('Content-Transfer-Encoding: binary');

		$this->Http()->ServerNoCache();

		$oAddressBookProvider = $this->AddressBookProvider($oAccount);
		return $oAddressBookProvider->IsActive() ?
			$oAddressBookProvider->Export('vcf') : false;
	}

	public function RawContactsCsv() : bool
	{
		$oAccount = $this->getAccountFromToken();

		\header('Content-Type: text/csv; charset=UTF-8');
		\header('Content-Disposition: attachment; filename="contacts.csv"');
		\header('Accept-Ranges: none');
		\header('Content-Transfer-Encoding: binary');

		$this->Http()->ServerNoCache();

		$oAddressBookProvider = $this->AddressBookProvider($oAccount);
		return $oAddressBookProvider->IsActive() ?
			$oAddressBookProvider->Export('csv') : false;
	}

	private int $iContactsImportFailed = 0;
	private bool $bContactsImportReachable = true;

	private function importContactsFromVcfFile(\RainLoop\Model\Account $oAccount, /*resource*/ $rFile): int
	{
		$iCount = 0;
		$oAddressBookProvider = $this->AddressBookProvider($oAccount);
		if (\is_resource($rFile) && $oAddressBookProvider && $oAddressBookProvider->IsActive()) {
			try
			{
				$this->logWrite('Import contacts from vcf');
				$oAddressBookProvider->ImportContacts(
					\RainLoop\Providers\AddressBook\Utils::VcfStreamToContacts($rFile), $iCount, $this->iContactsImportFailed);
			}
			catch (\Throwable $oExc)
			{
				$this->logException($oExc);
			}
		}
		return $iCount;
	}

	private function importContactsFromCsvFile(\RainLoop\Model\Account $oAccount, /*resource*/ $rFile): int
	{
		$iCount = 0;
		$oAddressBookProvider = $this->AddressBookProvider($oAccount);
		if (\is_resource($rFile) && $oAddressBookProvider && $oAddressBookProvider->IsActive()) {
			try
			{
				$this->logWrite('Import contacts from csv');
				$oAddressBookProvider->ImportContacts(
					\RainLoop\Providers\AddressBook\Utils::CsvStreamToContacts($rFile, '', $this->bContactsImportReachable),
					$iCount, $this->iContactsImportFailed);
			}
			catch (\Throwable $oExc)
			{
				$this->logException($oExc);
			}
		}
		return $iCount;
	}

}
