<?php

namespace RainLoop\Providers;

class AddressBook extends AbstractProvider
{
	/**
	 * @var \RainLoop\Providers\AddressBook\AddressBookInterface
	 */
	private $oDriver;

	public function __construct(?AddressBook\AddressBookInterface $oDriver)
	{
		$this->oDriver = $oDriver;
	}

	public function Test() : string
	{
		\sleep(1);
		return $this->oDriver ? $this->oDriver->Test() : 'Personal address book driver is not allowed';
	}

	public function IsActive() : bool
	{
		return $this->oDriver && $this->oDriver->IsSupported();
	}

	public function saveSyncSettings(string $url, string $user, callable $operation) : bool
	{
		return $this->oDriver instanceof AddressBook\PdoAddressBook
			? $this->oDriver->saveSyncSettings($url, $user, $operation) : $operation();
	}

	public function Sync(?callable $reload = null, string $confirmation = '') : bool
	{
		if (!$this->IsActive()) {
			return false;
		}
		return $this->oDriver instanceof AddressBook\PdoAddressBook
			? $this->oDriver->Sync($reload, $confirmation) : ('' === $confirmation && $this->oDriver->Sync());
	}

	public function Export(string $sType = 'vcf') : bool
	{
		return $this->IsActive() ? $this->oDriver->Export($sType) : false;
	}

	public function ContactSave(AddressBook\Classes\Contact $oContact) : bool
	{
		return $this->IsActive() ? $this->oDriver->ContactSave($oContact) : false;
	}

	/** Counts are kept when the source ends with an error. A null is a contact that can't be read. */
	public function ImportContacts(iterable $aContacts, int &$iCount, int &$iFailed) : void
	{
		if ($this->IsActive()) {
			if ($this->oDriver instanceof AddressBook\PdoAddressBook) {
				$this->oDriver->ImportContacts($aContacts, $iCount, $iFailed);
			} else foreach ($aContacts as $oContact) {
				$oContact && $this->oDriver->ContactSave($oContact) ? ++$iCount : ++$iFailed;
			}
		}
	}

	public function DeleteContacts(array $aContactIds) : bool
	{
		return $this->IsActive() ? $this->oDriver->DeleteContacts($aContactIds) : false;
	}

	public function DeleteAllContacts(string $sEmail) : bool
	{
		return $this->IsActive() ? $this->oDriver->DeleteAllContacts($sEmail) : false;
	}

	public function GetContacts(int $iOffset = 0, int $iLimit = 20, string $sSearch = '', int &$iResultCount = 0) : array
	{
		return $this->IsActive() ? $this->oDriver->GetContacts(
			\max(0, $iOffset),
			0 < $iLimit ? $iLimit : 20,
			\trim($sSearch),
			$iResultCount
		) : array();
	}

	public function GetContactByEmail(string $sEmail) : ?AddressBook\Classes\Contact
	{
		return $this->IsActive() ? $this->oDriver->GetContactByEmail($sEmail) : null;
	}

	public function GetContactByID($mID, bool $bIsStrID = false) : ?AddressBook\Classes\Contact
	{
		return $this->IsActive() ? $this->oDriver->GetContactByID($mID, $bIsStrID) : null;
	}

	/**
	 * @throws \InvalidArgumentException
	 */
	public function GetSuggestions(string $sSearch, int $iLimit = 20) : array
	{
		return $this->IsActive() ? $this->oDriver->GetSuggestions($sSearch, $iLimit) : array();
	}

	public function IncFrec(array $aEmails, bool $bCreateAuto = true) : bool
	{
		return $this->IsActive() ? $this->oDriver->IncFrec($aEmails, $bCreateAuto) : false;
	}
}
