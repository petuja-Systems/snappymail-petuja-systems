<?php

namespace RainLoop;

use RainLoop\Exceptions\ClientException;

class ActionsAdmin extends Actions
{
	use Actions\AdminDomains;

	public function DoAdminClearCache() : array
	{
		$this->Cacher()->GC(0);
		if (\is_dir(APP_PRIVATE_DATA . 'cache')) {
			\MailSo\Base\Utils::RecRmDir(APP_PRIVATE_DATA.'cache');
		}
		// The administrator stays signed in
		$this->saveAdminSession($this->getAdminAuthKey());
		return $this->TrueResponse();
	}

	public function DoAdminSettingsGet() : array
	{
		$aConfig = $this->Config()->jsonSerialize();
		unset($aConfig['version']);
		unset($aConfig['plugins']);
		unset($aConfig['webmail']['theme']);
		// The page "Security" changes these, it asks for the password and a code
		unset($aConfig['security']['admin_password'], $aConfig['security']['admin_totp']);
		if (\strlen($aConfig['contacts']['pdo_password'][0])) {
			$aConfig['contacts']['pdo_password'][0] = static::APP_DUMMY;
		}
		$aConfig['logs']['time_zone'][1] = '';
		$aConfig['logs']['time_zone'][2] = \DateTimeZone::listIdentifiers();
		$aConfig['login']['sign_me_auto'][2] = ['DefaultOff','DefaultOn','Unused'];
		$aConfig['defaults']['view_images'][2] = ['ask','match','always'];
		return $this->DefaultResponse($aConfig);
	}

	public function DoAdminSettingsSet() : array
	{
		$this->IsAdminLoggined();
		$aConfig = $this->GetActionParam('config', []);
		if (!\is_array($aConfig)) {
			throw new ClientException(Notifications::InvalidInputArgument);
		}
		if (\array_key_exists('plugins', $aConfig)) {
			throw new ClientException(Notifications::InvalidInputArgument);
		}
		if (isset($aConfig['webmail']) && \is_array($aConfig['webmail'])) {
			unset($aConfig['webmail']['theme']);
		}
		$bHasRequireTwoFactor = isset($aConfig['security'])
			&& \is_array($aConfig['security'])
			&& \array_key_exists('require_two_factor_auth', $aConfig['security']);
		if ($bHasRequireTwoFactor) {
			$this->requirePostForTwoFactorPolicy();
		}
		$mRequireTwoFactor = $bHasRequireTwoFactor
			? $aConfig['security']['require_two_factor_auth']
			: null;
		$bRequireTwoFactor = $bHasRequireTwoFactor
			? Config\Application::parseBoolean($mRequireTwoFactor)
			: null;
		if ($bHasRequireTwoFactor && null === $bRequireTwoFactor) {
			throw new ClientException(Notifications::InvalidInputArgument);
		}

		$oConfig = $this->Config();
		foreach ($aConfig as $sSection => $aItems) {
			if (!\is_array($aItems)) {
				throw new ClientException(Notifications::InvalidInputArgument);
			}
			foreach ($aItems as $sKey => $mValue) {
				if ('version' === $sSection && 'two_factor_policy_migration' === $sKey) {
					continue;
				}
				if ('security' === $sSection && 'require_two_factor_auth' === $sKey) {
					$oConfig->SetTwoFactorRequired($bRequireTwoFactor);
					continue;
				}
				if ('contacts' === $sSection && 'pdo_password' === $sKey && static::APP_DUMMY === $mValue) {
					continue;
				}
				$oConfig->Set($sSection, $sKey, $mValue);
			}
		}
		return $this->DefaultResponse($oConfig->Save());
	}

	public function DoAdminSettingsUpdate() : array
	{
//		sleep(3);
//		return $this->DefaultResponse(false);

		$this->IsAdminLoggined();

		$oConfig = $this->Config();
		$mRequireTwoFactor = null;
		if ($this->HasActionParam('RequireTwoFactor')) {
			$this->requirePostForTwoFactorPolicy();
			$mRequireTwoFactor = Config\Application::parseBoolean($this->GetActionParam('RequireTwoFactor'));
			if (null === $mRequireTwoFactor) {
				throw new ClientException(Notifications::InvalidInputArgument);
			}
		}

		$self = $this;

		$this->setConfigFromParams($oConfig, 'language', 'webmail', 'language', 'string', function ($sLanguage) use ($self) {
			return $self->ValidateLanguage($sLanguage, '', false);
		});

		$this->setConfigFromParams($oConfig, 'languageAdmin', 'admin_panel', 'language', 'string', function ($sLanguage) use ($self) {
			return $self->ValidateLanguage($sLanguage, '', true);
		});

		$this->setConfigFromParams($oConfig, 'proxyExternalImages', 'labs', 'use_local_proxy_for_external_images', 'bool');
		$this->setConfigFromParams($oConfig, 'autoVerifySignatures', 'security', 'auto_verify_signatures', 'bool');

		$this->setConfigFromParams($oConfig, 'allowLanguagesOnSettings', 'webmail', 'allow_languages_on_settings', 'bool');
		$this->setConfigFromParams($oConfig, 'allowLanguagesOnLogin', 'login', 'allow_languages_on_login', 'bool');
		$this->setConfigFromParams($oConfig, 'attachmentLimit', 'webmail', 'attachment_size_limit', 'int');

		$this->setConfigFromParams($oConfig, 'loginDefaultDomain', 'login', 'default_domain', 'string', function ($sDomain) {
			$sDomain = \ltrim(\trim($sDomain), '@');
			if ('' !== $sDomain && !\preg_match('/^[\p{L}\p{M}\p{N}._-]+$/uD', $sDomain)) {
				throw new ClientException(Notifications::InvalidInputArgument);
			}
			return $sDomain;
		});

		$this->setConfigFromParams($oConfig, 'contactsEnable', 'contacts', 'enable', 'bool');
		$this->setConfigFromParams($oConfig, 'contactsSync', 'contacts', 'allow_sync', 'bool');
		$this->setConfigFromParams($oConfig, 'contactsPdoDsn', 'contacts', 'pdo_dsn', 'string');
		$this->setConfigFromParams($oConfig, 'contactsPdoUser', 'contacts', 'pdo_user', 'string');
		$this->setConfigFromParams($oConfig, 'contactsPdoPassword', 'contacts', 'pdo_password', 'dummy');
		$this->setConfigFromParams($oConfig, 'contactsMySQLSSLCA', 'contacts', 'mysql_ssl_ca', 'string');
		$this->setConfigFromParams($oConfig, 'contactsMySQLSSLVerify', 'contacts', 'mysql_ssl_verify', 'bool');
		$this->setConfigFromParams($oConfig, 'contactsMySQLSSLCiphers', 'contacts', 'mysql_ssl_ciphers', 'string');
		$this->setConfigFromParams($oConfig, 'contactsSQLiteGlobal', 'contacts', 'sqlite_global', 'bool');
		$this->setConfigFromParams($oConfig, 'contactsSuggestionsLimit', 'contacts', 'suggestions_limit', 'int');
		$this->setConfigFromParams($oConfig, 'contactsPdoType', 'contacts', 'type', 'string', function ($sType) use ($self) {
			return Providers\AddressBook\PdoAddressBook::validPdoType($sType);
		});

		$this->setConfigFromParams($oConfig, 'CapaAdditionalAccounts', 'webmail', 'allow_additional_accounts', 'bool');
		$this->setConfigFromParams($oConfig, 'CapaIdentities', 'webmail', 'allow_additional_identities', 'bool');
		$this->setConfigFromParams($oConfig, 'CapaAttachmentThumbnails', 'interface', 'show_attachment_thumbnail', 'bool');
		$this->setConfigFromParams($oConfig, 'capaGnuPG', 'security', 'gnupg', 'bool');
		$this->setConfigFromParams($oConfig, 'capaOpenPGP', 'security', 'openpgp', 'bool');

		$this->setConfigFromParams($oConfig, 'determineUserLanguage', 'login', 'determine_user_language', 'bool');
		$this->setConfigFromParams($oConfig, 'determineUserDomain', 'login', 'determine_user_domain', 'bool');

		$this->setConfigFromParams($oConfig, 'title', 'webmail', 'title', 'string');
		$this->setConfigFromParams($oConfig, 'loadingDescription', 'webmail', 'loading_description', 'string');
		$this->setConfigFromParams($oConfig, 'faviconUrl', 'webmail', 'favicon_url', 'string');

		if (null !== $mRequireTwoFactor) {
			$oConfig->SetTwoFactorRequired($mRequireTwoFactor);
		}

		return $this->DefaultResponse($oConfig->Save());
	}

	private function requirePostForTwoFactorPolicy() : void
	{
		if ('POST' !== \strtoupper($_SERVER['REQUEST_METHOD'] ?? '')) {
			throw new ClientException(Notifications::AuthError);
		}
	}

	/**
	 * @throws \MailSo\RuntimeException
	 */
	public function DoAdminLogin() : array
	{
		$sLogin = trim($this->GetActionParam('Login', ''));
		$oPassword = new \SnappyMail\SensitiveString($this->GetActionParam('Password', ''));

		$totp = $this->Config()->Get('security', 'admin_totp', '');
		$oLimiter = new \SnappyMail\LoginAbuseLimiter(APP_PRIVATE_DATA . 'login-abuse', APP_SALT);
		$aTicket = $oLimiter->reserve('admin', $this->Http()->GetClientIp(), [
			$this->Config()->Get('security', 'admin_login', '')
		]);

		// \explode(':',`getent shadow root`)[1];
		if (!$aTicket || !\strlen($sLogin) || !\strlen($oPassword) ||
			!$this->Config()->Get('security', 'allow_admin_panel', true) ||
			$sLogin !== $this->Config()->Get('security', 'admin_login', '') ||
			!$this->Config()->ValidatePassword($oPassword)
			|| ($totp && !$this->useAdminCode($totp, (string) $this->GetActionParam('TOTP', ''))))
		{
			$this->LoggerAuthHelper(null, $sLogin, true);
			$this->loginErrorDelay();
			throw new ClientException(Notifications::AuthError);
		}
		if (!$oLimiter->release($aTicket)) {
			$this->loginErrorDelay();
			throw new ClientException(Notifications::AuthError);
		}

		$sToken = $this->setAdminAuthToken();

		return $this->DefaultResponse($sToken ? $this->AppData(true) : false);
	}

	public function DoAdminLogout() : array
	{
		$sAdminKey = $this->getAdminAuthKey();
		if ($sAdminKey) {
			$this->Cacher(null, true)->Delete(KeyPathHelper::SessionAdminKey($sAdminKey));
		}
		\SnappyMail\Cookies::clear(static::$AUTH_ADMIN_TOKEN_KEY);
		return $this->TrueResponse();
	}

	public function DoAdminContactsTest() : array
	{
		$this->IsAdminLoggined();

		$oConfig = $this->Config();
		$this->setConfigFromParams($oConfig, 'PdoDsn', 'contacts', 'pdo_dsn', 'string');
		$this->setConfigFromParams($oConfig, 'PdoUser', 'contacts', 'pdo_user', 'string');
		$this->setConfigFromParams($oConfig, 'PdoPassword', 'contacts', 'pdo_password', 'dummy');
		$this->setConfigFromParams($oConfig, 'PdoType', 'contacts', 'type', 'string', function ($sType) {
			return Providers\AddressBook\PdoAddressBook::validPdoType($sType);
		});
		$this->setConfigFromParams($oConfig, 'MySQLSSLCA', 'contacts', 'mysql_ssl_ca', 'string');
		$this->setConfigFromParams($oConfig, 'MySQLSSLVerify', 'contacts', 'mysql_ssl_verify', 'bool');
		$this->setConfigFromParams($oConfig, 'MySQLSSLCiphers', 'contacts', 'mysql_ssl_ciphers', 'string');
		$this->setConfigFromParams($oConfig, 'SQLiteGlobal', 'contacts', 'sqlite_global', 'bool');

		$sTestMessage = '';
		try {
			$AddressBook = new Providers\AddressBook(new Providers\AddressBook\PdoAddressBook());
			$AddressBook->SetLogger($this->oLogger);
			$sTestMessage = $AddressBook->Test();
		} catch (\Throwable $e) {
			\SnappyMail\LOG::error('AddressBook', $e->getMessage()."\n".$e->getTraceAsString());
			$sTestMessage = $e->getMessage();
		}

		return $this->DefaultResponse(array(
			'Result' => '' === $sTestMessage,
			'Message' => \MailSo\Base\Utils::Utf8Clear($sTestMessage)
		));
	}

	public function DoAdminPasswordUpdate() : array
	{
		$this->IsAdminLoggined();

		$oConfig = $this->Config();

		$oPassword = new \SnappyMail\SensitiveString($this->GetActionParam('Password', ''));

		$oNewPassword = new \SnappyMail\SensitiveString($this->GetActionParam('newPassword', ''));

		$passfile = APP_PRIVATE_DATA.'admin_password.txt';

		if (!$oConfig->ValidatePassword($oPassword)) {
			throw new ClientException(Notifications::AuthError);
		}

		$sLogin = \trim($this->GetActionParam('Login', ''));
		if (\strlen($sLogin)) {
			$oConfig->Set('security', 'admin_login', $sLogin);
		}

		$sSecret = \trim($this->GetActionParam('TOTP', ''));
		if (static::APP_DUMMY !== $sSecret) {
			// Without a valid code nobody could sign in after a wrong scan
			if (\strlen($sSecret) && (!\preg_match('/^[A-Z2-7]{16,}$/D', $sSecret)
			 || !\SnappyMail\TOTP::Verify($sSecret, \trim($this->GetActionParam('TOTPCode', ''))))) {
				throw new ClientException(Notifications::InvalidInputArgument);
			}
			$oConfig->Set('security', 'admin_totp', $sSecret);
		}

		if (\strlen($oNewPassword)) {
			if (8 > \mb_strlen((string) $oNewPassword)) {
				throw new ClientException(Notifications::InvalidInputArgument, null, 'The new password is too short');
			}
			$oConfig->SetPassword($oNewPassword);
			if (\is_file($passfile) && \trim(\file_get_contents($passfile)) !== (string) $oNewPassword) {
				\unlink($passfile);
			}
		}

		$bResult = $oConfig->Save();
		// Other sessions end, this one goes on
		$bResult && $this->saveAdminSession($this->getAdminAuthKey());

		return $this->DefaultResponse($bResult
			? array('Weak' => \is_file($passfile))
			: false);
	}

	public function DoAdminInfo() : array
	{
		$this->IsAdminLoggined();

		$oCoreUpdater = new \SnappyMail\CoreUpdater();
		// Asks the server of SnappyMail, only of use when this installation can be updated
		$info = $oCoreUpdater->canUpdateCore() ? $oCoreUpdater->getLatestCoreInfo() : null;

		$sVersion = empty($info->version) ? '' : $info->version;

		$bShowWarning = false;
		if (!empty($info->warnings) && !SNAPPYMAIL_DEV) {
			foreach ($info->warnings as $sWarningVersion) {
				$sWarningVersion = \trim($sWarningVersion);

				if (\version_compare(APP_VERSION, $sWarningVersion, '<')
				 && \version_compare($sVersion, $sWarningVersion, '>='))
				{
					$bShowWarning = true;
					break;
				}
			}
		}

		$aWarnings = [];
		if (!\version_compare(APP_VERSION, '2.0', '>')) {
			$aWarnings[] = APP_VERSION;
		}
		if (!\is_writable(\dirname(APP_VERSION_ROOT_PATH))) {
			$aWarnings[] = 'Can not write into: ' . \dirname(APP_VERSION_ROOT_PATH);
		}
		if (!\is_writable(APP_INDEX_ROOT_PATH . 'index.php')) {
			$aWarnings[] = 'Can not edit: ' . APP_INDEX_ROOT_PATH . 'index.php';
		}

		$aResult = [
			'system' => [
				'load' => \is_callable('sys_getloadavg') ? \sys_getloadavg() : null
			],
			'core' => [
				 'updatable' => $oCoreUpdater->canUpdateCore(),
				 'warning' => $bShowWarning,
				 'version' => $sVersion,
				 'versionCompare' => \version_compare(APP_VERSION, $sVersion),
				 'warnings' => $aWarnings
			],
			'php' => [
				[
					'name' => 'PHP ' . PHP_VERSION,
					'loaded' => true,
					'version' => PHP_VERSION
				],
				[
					'name' => 'PHP 64bit',
					'loaded' => PHP_INT_SIZE == 8,
					'version' => PHP_INT_SIZE
				]
			]
		];

		foreach (['APCu', 'cURL','Fileinfo','iconv','intl','LDAP','redis','Tidy','uuid','Zip'] as $name) {
			$aResult['php'][] = [
				'name' => $name,
				'loaded' => \extension_loaded(\strtolower($name)),
				'version' => \phpversion($name)
			];
		}

		$aResult['php'][] = [
			'name' => 'Phar',
			'loaded' => \class_exists('PharData'),
			'version' => \phpversion('phar')
		];

		$aResult['php'][] = [
			'name' => 'Contacts database:',
			'loaded' => \extension_loaded('pdo_mysql') || \extension_loaded('pdo_pgsql') || \extension_loaded('pdo_sqlite'),
			'version' => 0
		];
		foreach (['pdo_mysql','pdo_pgsql','pdo_sqlite'] as $name) {
			$aResult['php'][] = [
				'name' => "- {$name}",
				'loaded' => \extension_loaded(\strtolower($name)),
				'version' => \phpversion($name)
			];
		}

		$aResult['php'][] = [
			'name' => 'Crypt:',
			'loaded' => true,
			'version' => 0
		];
		foreach (['Sodium','OpenSSL','XXTEA','GnuPG'] as $name) {
			$aResult['php'][] = [
				'name' => '- ' . (('OpenSSL' === $name && \defined('OPENSSL_VERSION_TEXT')) ? OPENSSL_VERSION_TEXT : $name),
				'loaded' => \extension_loaded(\strtolower($name)),
				'version' => \phpversion($name)
			];
		}

		$aResult['php'][] = [
			'name' => 'Image processing:',
			'loaded' => \extension_loaded('gd') || \extension_loaded('gmagick') || \extension_loaded('imagick'),
			'version' => 0
		];
		foreach (['GD','Gmagick','Imagick'] as $name) {
			$aResult['php'][] = [
				'name' => "- {$name}",
				'loaded' => \extension_loaded(\strtolower($name)),
				'version' => \phpversion($name)
			];
		}

		return $this->DefaultResponse($aResult);
	}

	public function DoAdminUpgradeCore() : array
	{
		\header('Connection: close');
		return $this->DefaultResponse((new \SnappyMail\CoreUpdater())->update());
	}

	public function DoAdminQRCode() : array
	{
		$user = (string) $this->GetActionParam('username', '');
		$secret = (string) $this->GetActionParam('TOTP', '');
		$issuer = \rawurlencode(API::Config()->Get('webmail', 'title', 'SnappyMail'));
		$QR = \SnappyMail\QRCode::getMinimumQRCode(
			"otpauth://totp/{$issuer}:{$user}?secret={$secret}&issuer={$issuer}",
//			"otpauth://totp/{$user}?secret={$secret}",
			\SnappyMail\QRCode::ERROR_CORRECT_LEVEL_M
		);
		return $this->DefaultResponse($QR->__toString());
	}

	/**
	 * Accepts every code only once
	 */
	private function useAdminCode(string $sSecret, string $sCode) : bool
	{
		$iCounter = \SnappyMail\TOTP::MatchingCounter($sSecret, $sCode);
		if (null === $iCounter) {
			return false;
		}
		// Not in the cache: it can be cleared, and two requests could read it at once
		$rFile = @\fopen(APP_PRIVATE_DATA . 'admin-code', 'c+');
		if (!$rFile || !\flock($rFile, LOCK_EX)) {
			$this->logWrite('The last used admin code can not be stored', \LOG_ERR);
			return false;
		}
		@\chmod(APP_PRIVATE_DATA . 'admin-code', 0600);
		$sKey = \md5($sSecret . APP_SALT);
		$aUsed = \explode(' ', (string) \stream_get_contents($rFile));
		if ($sKey === $aUsed[0] && $iCounter <= (int) ($aUsed[1] ?? 0)) {
			return false;
		}
		return \rewind($rFile) && \ftruncate($rFile, 0) && \fwrite($rFile, "{$sKey} {$iCounter}") && \fflush($rFile);
	}

	private function saveAdminSession(string $sKey) : bool
	{
		return $sKey && $this->Cacher(null, true)->Set(KeyPathHelper::SessionAdminKey($sKey), $this->adminSessionValue());
	}

	private function setAdminAuthToken() : string
	{
		$sRand = \MailSo\Base\Utils::Sha1Rand();
		if (!$this->saveAdminSession($sRand)) {
			throw new \RuntimeException('Failed to store admin token');
		}
		$sToken = Utils::EncodeKeyValuesQ(array('token', $sRand));
		if (!$sToken) {
			throw new \RuntimeException('Failed to encode admin token');
		}
		\SnappyMail\Cookies::set(static::$AUTH_ADMIN_TOKEN_KEY, $sToken);
		return $sToken;
	}

	private function setConfigFromParams(Config\Application $oConfig, string $sParamName, string $sConfigSector, string $sConfigName, string $sType = 'string', ?callable $mStringCallback = null): void
	{
		if ($this->HasActionParam($sParamName)) {
			$sValue = $this->GetActionParam($sParamName, '');
			switch ($sType) {
				default:
				case 'string':
					$sValue = (string)$sValue;
					if ($mStringCallback && is_callable($mStringCallback)) {
						$sValue = $mStringCallback($sValue);
					}

					$oConfig->Set($sConfigSector, $sConfigName, $sValue);
					break;

				case 'dummy':
					$sValue = (string) $this->GetActionParam($sParamName, static::APP_DUMMY);
					if (static::APP_DUMMY !== $sValue) {
						$oConfig->Set($sConfigSector, $sConfigName, $sValue);
					}
					break;

				case 'int':
					$iValue = (int)$sValue;
					$oConfig->Set($sConfigSector, $sConfigName, $iValue);
					break;

				case 'bool':
					$oConfig->Set($sConfigSector, $sConfigName, !empty($sValue) && 'false' !== $sValue);
					break;
			}
		}
	}

	public static function AdminAppData(Actions $oActions, array &$aResult): void
	{
		$oConfig = $oActions->Config();
		$aResult['Admin'] = [
			'host' => '' !== $oConfig->Get('admin_panel', 'host', ''),
			'path' => $oConfig->Get('admin_panel', 'key', '') ?: 'admin',
			'allowed' => (bool)$oConfig->Get('security', 'allow_admin_panel', true)
		];

		$aResult['Auth'] = $oActions->IsAdminLoggined(false);
		if ($aResult['Auth']) {
			$aResult['RequireTwoFactor'] = (bool) $oConfig->Get('security', 'require_two_factor_auth', false);
			$aResult['adminLogin'] = (string)$oConfig->Get('security', 'admin_login', '');
			$aResult['adminTOTP'] = $oConfig->Get('security', 'admin_totp', '') ? static::APP_DUMMY : '';
			$aResult['loginDefaultDomain'] = $oConfig->Get('login', 'default_domain', '');
			$aResult['determineUserLanguage'] = (bool)$oConfig->Get('login', 'determine_user_language', true);
			$aResult['determineUserDomain'] = (bool)$oConfig->Get('login', 'determine_user_domain', false);

			$aResult['supportedPdoDrivers'] = \RainLoop\Pdo\Base::getAvailableDrivers();

			$aResult['contactsEnable'] = (bool)$oConfig->Get('contacts', 'enable', false);
			$aResult['contactsSync'] = (bool)$oConfig->Get('contacts', 'allow_sync', false);
			$aResult['contactsPdoType'] = Providers\AddressBook\PdoAddressBook::validPdoType($oConfig->Get('contacts', 'type', 'sqlite'));
			$aResult['contactsPdoDsn'] = (string)$oConfig->Get('contacts', 'pdo_dsn', '');
			$aResult['contactsPdoType'] = (string)$oConfig->Get('contacts', 'type', '');
			$aResult['contactsPdoUser'] = (string)$oConfig->Get('contacts', 'pdo_user', '');
			$aResult['contactsPdoPassword'] = static::APP_DUMMY;
			$aResult['contactsMySQLSSLCA'] = (string) $oConfig->Get('contacts', 'mysql_ssl_ca', '');
			$aResult['contactsMySQLSSLVerify'] = !!$oConfig->Get('contacts', 'mysql_ssl_verify', true);
			$aResult['contactsMySQLSSLCiphers'] = (string) $oConfig->Get('contacts', 'mysql_ssl_ciphers', '');
			$aResult['contactsSQLiteGlobal'] = !!$oConfig->Get('contacts', 'sqlite_global', \is_file(APP_PRIVATE_DATA . '/AddressBook.sqlite'));
			$aResult['contactsSuggestionsLimit'] = (int)$oConfig->Get('contacts', 'suggestions_limit', 20);

			$aResult['faviconUrl'] = $oConfig->Get('webmail', 'favicon_url', '');

			$aResult['weakPassword'] = \is_file(APP_PRIVATE_DATA.'admin_password.txt');

			$aResult['Admin']['language'] = $oActions->ValidateLanguage($oConfig->Get('admin_panel', 'language', 'en'), '', true);
			$aResult['Admin']['languages'] = \SnappyMail\L10n::getLanguages(true);
			$aResult['Admin']['clientLanguage'] = $oActions->ValidateLanguage($oActions->detectClientLanguage(true), '', true, true);

			$gnupg = \SnappyMail\PGP\GnuPG::getInstance('');
			$aResult['gnupg'] = $gnupg ? $gnupg->getEngineInfo()['version'] : null;
		} else {
			$passfile = APP_PRIVATE_DATA.'admin_password.txt';
			$sPassword = $oConfig->Get('security', 'admin_password', '');
			if (!$sPassword) {
				$sPassword = \substr(\base64_encode(\random_bytes(16)), 0, 12);
				Utils::saveFile($passfile, $sPassword . "\n");
//				\chmod($passfile, 0600);
				$oConfig->SetPassword(new \SnappyMail\SensitiveString($sPassword));
				$oConfig->Save();
			}
		}
	}
}
