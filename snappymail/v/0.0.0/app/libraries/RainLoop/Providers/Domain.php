<?php

namespace RainLoop\Providers;

use RainLoop\Notifications;
use RainLoop\Exceptions\ClientException;

class Domain extends AbstractProvider
{
	private Domain\DomainInterface $oDriver;

	public function __construct(Domain\DomainInterface $oDriver)
	{
		$this->oDriver = $oDriver;
	}

	public function Load(string $sName, bool $bFindWithWildCard = false, bool $bCheckDisabled = true, bool $bCheckAliases = true) : ?\RainLoop\Model\Domain
	{
		return $this->oDriver->Load($sName, $bFindWithWildCard, $bCheckDisabled, $bCheckAliases);
	}

	public function Save(\RainLoop\Model\Domain $oDomain) : bool
	{
		static::checkName($oDomain->Name());
		return $this->oDriver->Save($oDomain);
	}

	public function SaveAlias(string $sName, string $sAlias) : bool
	{
		if ($this->Load($sName, false, false)) {
			throw new ClientException(\RainLoop\Notifications::DomainAlreadyExists);
		}
		static::checkName($sName);
		return $this->oDriver->SaveAlias($sName, $sAlias);
	}

	/** The name is also the name of the file */
	private static function checkName(string $sName) : void
	{
		if (!\preg_match('/^[\p{L}\p{M}\p{N}*._-]+$/uD', $sName) || \str_contains($sName, '..')) {
			throw new ClientException(\RainLoop\Notifications::InvalidInputArgument);
		}
	}

	public function Delete(string $sName) : bool
	{
		return $this->oDriver->Delete($sName);
	}

	public function Disable(string $sName, bool $bDisabled) : bool
	{
		return $this->oDriver->Disable($sName, $bDisabled);
	}

	public function GetList(bool $bIncludeAliases = true) : array
	{
		return $this->oDriver->GetList($bIncludeAliases);
	}

	public function LoadOrCreateNewFromAction(\RainLoop\Actions $oActions, ?string $sNameForTest = null) : ?\RainLoop\Model\Domain
	{
		$sName = \mb_strtolower(\trim((string) $oActions->GetActionParam('name', '')));
		if (\strlen($sName) && $sNameForTest && !\str_contains($sName, '*')) {
			$sNameForTest = null;
		}
		if (\strlen($sName) || $sNameForTest) {
			if (!$sNameForTest && !empty($oActions->GetActionParam('create', 0))
			 && ($this->Load($sName) || $this->Load($sName, false, false, false))) {
				throw new ClientException(\RainLoop\Notifications::DomainAlreadyExists);
			}
			$aDomain = [
				'IMAP' => $oActions->GetActionParam('IMAP'),
				'SMTP' => $oActions->GetActionParam('SMTP'),
				'Sieve' => $oActions->GetActionParam('Sieve'),
				'whiteList' => $oActions->GetActionParam('whiteList')
			];
			// The dialog does not send every option, keep the stored value of the others
			$oStored = \strlen($sName) ? $this->Load($sName, false, false, false) : null;
			if ($oStored) {
				$oStored = $oStored->jsonSerialize();
				foreach (['IMAP', 'SMTP', 'Sieve'] as $sType) {
					if (\is_array($aDomain[$sType])) {
						$aStored = $oStored[$sType]->jsonSerialize();
						// The dialog names it "secure"
						unset($aStored['type']);
						$aDomain[$sType] = \array_replace($aStored, $aDomain[$sType]);
					}
				}
			}
			return \RainLoop\Model\Domain::fromArray($sNameForTest ?: $sName, $aDomain);
		}
		return null;
	}

	public function IsActive() : bool
	{
		return $this->oDriver instanceof Domain\DomainInterface;
	}

	public function getByEmailAddress(string $sEmail) : \RainLoop\Model\Domain
	{
		$oDomain = $this->Load(\MailSo\Base\Utils::getEmailAddressDomain($sEmail), true);
		if (!$oDomain) {
			throw new ClientException(Notifications::DomainNotAllowed, null, "{$sEmail} has no domain configuration");
		}
		if (!$oDomain->ValidateWhiteList($sEmail)) {
			throw new ClientException(Notifications::AccountNotAllowed, null, "{$sEmail} not whitelisted");
		}
		return $oDomain;
	}
}
