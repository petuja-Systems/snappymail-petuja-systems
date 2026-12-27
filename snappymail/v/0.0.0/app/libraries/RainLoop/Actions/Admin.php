<?php

namespace RainLoop\Actions;

use RainLoop\Exceptions\ClientException;
use RainLoop\KeyPathHelper;
use RainLoop\Notifications;
use RainLoop\Utils;

trait Admin
{
	protected static string $AUTH_ADMIN_TOKEN_KEY = 'smadmin';

	public function IsAdminLoggined(bool $bThrowExceptionOnFalse = true) : bool
	{
		if ($this->Config()->Get('security', 'allow_admin_panel', true)) {
			$sAdminKey = $this->getAdminAuthKey();
			if ($sAdminKey && \hash_equals($this->adminSessionValue(),
				(string) $this->Cacher(null, true)->Get(KeyPathHelper::SessionAdminKey($sAdminKey)))) {
				return true;
			}
		}

		if ($bThrowExceptionOnFalse) {
			throw new ClientException(Notifications::AuthError);
		}

		return false;
	}

	/**
	 * Belongs to the password and the secret for codes, so a change of them ends every admin session
	 */
	protected function adminSessionValue() : string
	{
		$oConfig = $this->Config();
		return \hash_hmac('sha256', \json_encode([
			(string) $oConfig->Get('security', 'admin_password', ''),
			(string) $oConfig->Get('security', 'admin_totp', '')
		]), APP_SALT);
	}

	protected function getAdminAuthKey() : string
	{
		$cookie = \SnappyMail\Cookies::get(static::$AUTH_ADMIN_TOKEN_KEY);
		if ($cookie) {
			$aAdminHash = Utils::DecodeKeyValuesQ($cookie);
			if (!empty($aAdminHash[1]) && 'token' === $aAdminHash[0]) {
				return $aAdminHash[1];
			}
			\SnappyMail\Cookies::clear(static::$AUTH_ADMIN_TOKEN_KEY);
		}
		return '';
	}
}
