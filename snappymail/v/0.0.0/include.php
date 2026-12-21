<?php
if (defined('APP_VERSION_ROOT_PATH')) {
	return;
}

// Arguments are captured when an exception is created, before any logger runs.
if (is_callable('ini_get') && '1' !== ini_get('zend.exception_ignore_args') && is_callable('ini_set')) {
	ini_set('zend.exception_ignore_args', '1');
}
if (!is_callable('ini_get') || '1' !== ini_get('zend.exception_ignore_args')) {
	http_response_code(500);
	echo 'Required PHP security configuration is unavailable.';
	exit(1);
}

// PHP 8
if (PHP_VERSION_ID < 80000) {
	require __DIR__ . '/app/libraries/polyfill/php8.php';
}

if (!extension_loaded('ctype')) {
	require __DIR__ . '/app/libraries/polyfill/ctype.php';
}

if (!extension_loaded('intl')) {
	require __DIR__ . '/app/libraries/polyfill/intl.php';
}

if (!defined('APP_VERSION')) {
	define('APP_VERSION', basename(__DIR__));
}
if (!defined('SNAPPYMAIL_DEV')) {
	define('SNAPPYMAIL_DEV', '0.0.0' === APP_VERSION);
}

if (!defined('APP_INDEX_ROOT_PATH')) {
	define('APP_INDEX_ROOT_PATH', dirname(dirname(dirname(__DIR__))) . DIRECTORY_SEPARATOR);
}

// revoke permissions
umask(0077);

ini_set('register_globals', '0');
ini_set('xdebug.max_nesting_level', '500');

define('APP_VERSION_ROOT_PATH', __DIR__ . DIRECTORY_SEPARATOR);

date_default_timezone_set('UTC');

$sCustomDataPath = '';
$sCustomConfiguration = '';

if (is_file(APP_INDEX_ROOT_PATH.'include.php')) {
	include_once APP_INDEX_ROOT_PATH.'include.php';
}

$sPrivateDataFolderInternalName = '';
if (defined('MULTIDOMAIN')) {
	$sPrivateDataFolderInternalName = strtolower(trim(empty($_SERVER['HTTP_HOST']) ? (empty($_SERVER['SERVER_NAME']) ? '' : $_SERVER['SERVER_NAME']) : $_SERVER['HTTP_HOST']));
	$sPrivateDataFolderInternalName = 'www.' === substr($sPrivateDataFolderInternalName, 0, 4) ? substr($sPrivateDataFolderInternalName, 4) : $sPrivateDataFolderInternalName;
	$sPrivateDataFolderInternalName = preg_replace('/^.+@/', '', preg_replace('/(.+\\..+):[\d]+$/', '$1', $sPrivateDataFolderInternalName));
	$sPrivateDataFolderInternalName = in_array($sPrivateDataFolderInternalName, array('', '127.0.0.1', '::1')) ? 'localhost' : $sPrivateDataFolderInternalName;
}
define('APP_PRIVATE_DATA_NAME', $sPrivateDataFolderInternalName ?: '_default_');
unset($sPrivateDataFolderInternalName);

if (!defined('APP_DATA_FOLDER_PATH')) {
	$sCustomDataPath = rtrim(trim(function_exists('__get_custom_data_full_path') ? __get_custom_data_full_path() : $sCustomDataPath), '\\/');
	define('APP_DATA_FOLDER_PATH', strlen($sCustomDataPath) ? $sCustomDataPath.'/' : APP_INDEX_ROOT_PATH.'data/');
}
unset($sCustomDataPath);

// Fresh native installations require a pre-provisioned private data directory.
// Existing deployments retain their established storage and recovery behavior.
if (defined('PETUJA_NATIVE_STORAGE_ONLY') && !is_bool(PETUJA_NATIVE_STORAGE_ONLY)) {
	http_response_code(500);
	exit('Private data configuration is unavailable.');
}
$petujaNativeMode = defined('PETUJA_NATIVE_STORAGE_ONLY') && PETUJA_NATIVE_STORAGE_ONLY;
if ($petujaNativeMode) {
	$petujaDataPath = APP_DATA_FOLDER_PATH;
	$petujaDataRoot = is_string($petujaDataPath) && str_starts_with($petujaDataPath, '/')
		&& str_ends_with($petujaDataPath, '/') && '/' !== $petujaDataPath
		? realpath(rtrim($petujaDataPath, '/')) : false;
	$petujaAppRoot = realpath(APP_INDEX_ROOT_PATH);
	$petujaDocumentRoot = isset($_SERVER['DOCUMENT_ROOT']) && is_string($_SERVER['DOCUMENT_ROOT'])
		? realpath($_SERVER['DOCUMENT_ROOT']) : false;
	$petujaDataStat = false !== $petujaDataRoot ? @stat($petujaDataRoot) : false;
	$petujaInvalid = 'Linux' !== PHP_OS_FAMILY || false === $petujaDataRoot
		|| $petujaDataRoot !== rtrim($petujaDataPath, '/')
		|| false === $petujaAppRoot || false === $petujaDocumentRoot
		|| false === $petujaDataStat || !is_dir($petujaDataRoot)
		|| 0700 !== ($petujaDataStat['mode'] & 07777)
		|| !function_exists('posix_geteuid') || 0 === posix_geteuid()
		|| $petujaDataStat['uid'] !== posix_geteuid()
		|| !is_readable($petujaDataRoot) || !is_writable($petujaDataRoot) || !is_executable($petujaDataRoot);
	if (!$petujaInvalid) {
		foreach ([$petujaAppRoot, $petujaDocumentRoot] as $petujaWebRoot) {
			if ($petujaDataRoot === $petujaWebRoot
				|| str_starts_with($petujaDataRoot, rtrim($petujaWebRoot, '/').'/')
				|| str_starts_with($petujaWebRoot, rtrim($petujaDataRoot, '/').'/')) {
				$petujaInvalid = true;
				break;
			}
		}
	}
	unset($petujaDataPath, $petujaAppRoot, $petujaDocumentRoot, $petujaDataStat, $petujaWebRoot);
	if ($petujaInvalid) {
		unset($petujaInvalid);
		http_response_code(500);
		exit('Private data configuration is unavailable.');
	}
	unset($petujaInvalid);

	$petujaFail = static function (): never {
		http_response_code(500);
		exit('Private data configuration is unavailable.');
	};
	$petujaPrivateFile = static function (string $path, $stat): bool {
		return is_array($stat) && !is_link($path) && 0100000 === ($stat['mode'] & 0170000)
			&& 0600 === ($stat['mode'] & 07777) && 1 === $stat['nlink']
			&& posix_geteuid() === $stat['uid'];
	};
	$petujaSyncDirectory = static function (string $path): bool {
		$handle = @fopen($path, 'r');
		if (!$handle) return false;
		try { return function_exists('fsync') && @fsync($handle); }
		finally { fclose($handle); }
	};
	$petujaMarkerPath = $petujaDataRoot.'/.petuja-native-install';
	$petujaLockPath = $petujaDataRoot.'/.petuja-native-init.lock';
	$petujaMarker = "petuja.email/native-install/v1\n";
	if (!file_exists($petujaMarkerPath) && !is_link($petujaMarkerPath)) {
		$petujaEntries = @scandir($petujaDataRoot);
		if (false === $petujaEntries || (array_diff($petujaEntries, ['.', '..', '.petuja-native-init.lock'])
			&& !file_exists($petujaMarkerPath))) {
			$petujaFail();
		}
	}
	$petujaLockStat = @lstat($petujaLockPath);
	if (false !== $petujaLockStat && !$petujaPrivateFile($petujaLockPath, $petujaLockStat)) {
		$petujaFail();
	}
	$petujaInitLock = @fopen($petujaLockPath, 'c+b');
	$petujaLockStat = @lstat($petujaLockPath);
	$petujaOpenStat = $petujaInitLock ? fstat($petujaInitLock) : false;
	if (!$petujaInitLock || !$petujaPrivateFile($petujaLockPath, $petujaLockStat)
		|| !is_array($petujaOpenStat) || $petujaOpenStat['dev'] !== $petujaLockStat['dev']
		|| $petujaOpenStat['ino'] !== $petujaLockStat['ino'] || !flock($petujaInitLock, LOCK_EX)) {
		$petujaFail();
	}
	clearstatcache(true, $petujaMarkerPath);
	$petujaMarkerStat = @lstat($petujaMarkerPath);
	if (false === $petujaMarkerStat) {
		$petujaEntries = @scandir($petujaDataRoot);
		if (false === $petujaEntries || array_diff($petujaEntries, ['.', '..', '.petuja-native-init.lock'])) {
			$petujaFail();
		}
		$petujaMarkerHandle = @fopen($petujaMarkerPath, 'x+b');
		if (!$petujaMarkerHandle || fwrite($petujaMarkerHandle, $petujaMarker) !== strlen($petujaMarker)
			|| !fflush($petujaMarkerHandle) || !function_exists('fsync') || !fsync($petujaMarkerHandle)) {
			$petujaFail();
		}
		fclose($petujaMarkerHandle);
		if (!$petujaSyncDirectory($petujaDataRoot)) $petujaFail();
		$petujaMarkerStat = @lstat($petujaMarkerPath);
	}
	if (!$petujaPrivateFile($petujaMarkerPath, $petujaMarkerStat)
		|| $petujaMarkerStat['size'] !== strlen($petujaMarker)
		|| @file_get_contents($petujaMarkerPath) !== $petujaMarker) {
		$petujaFail();
	}
	$petujaSaltPath = $petujaDataRoot.'/SALT.php';
	$petujaSaltStat = @lstat($petujaSaltPath);
	$petujaFreshSalt = null;
	if (false !== $petujaSaltStat) {
		if (!$petujaPrivateFile($petujaSaltPath, $petujaSaltStat) || $petujaSaltStat['size'] > 256) $petujaFail();
		$petujaFreshSalt = @file_get_contents($petujaSaltPath);
		if (!is_string($petujaFreshSalt) || !preg_match('/\\A<\\?php \\/\\/[a-f0-9]{96}\\z/D', $petujaFreshSalt)) {
			$petujaFail();
		}
	} else {
		$petujaEntries = @scandir($petujaDataRoot);
		if (false === $petujaEntries || array_diff($petujaEntries,
			['.', '..', '.petuja-native-init.lock', '.petuja-native-install'])) $petujaFail();
	}
}

if (!defined('APP_CONFIGURATION_NAME')) {
	define('APP_CONFIGURATION_NAME', function_exists('__get_additional_configuration_name')
		? trim(__get_additional_configuration_name()) : $sCustomConfiguration);
}
unset($sCustomConfiguration);

//$sData = is_file(APP_DATA_FOLDER_PATH.'DATA.php') ? file_get_contents(APP_DATA_FOLDER_PATH.'DATA.php') : '';
//define('APP_PRIVATE_DATA', APP_DATA_FOLDER_PATH.'_data_'.($sData ? md5($sData) : '').'/'.APP_PRIVATE_DATA_NAME.'/');
define('APP_PRIVATE_DATA', APP_DATA_FOLDER_PATH.'_data_/'.APP_PRIVATE_DATA_NAME.'/');

ini_set('default_charset', 'UTF-8');
ini_set('internal_encoding', 'UTF-8');

if (!defined('SNAPPYMAIL_LIBRARIES_PATH')) {
	define('SNAPPYMAIL_LIBRARIES_PATH', rtrim(realpath(__DIR__), '\\/').'/app/libraries/');

	if (false === set_include_path(SNAPPYMAIL_LIBRARIES_PATH . PATH_SEPARATOR . get_include_path())) {
		exit('set_include_path() failed. Probably due to Apache config using php_admin_value instead of php_value');
	}

	spl_autoload_extensions('.php');
	/** lowercase autoloader */
	spl_autoload_register();
	/** case-sensitive autoloader */
	spl_autoload_register(function($sClassName){
		$file = SNAPPYMAIL_LIBRARIES_PATH . strtr($sClassName, '\\', DIRECTORY_SEPARATOR) . '.php';
//		if ($file = stream_resolve_include_path(strtr($sClassName, '\\', DIRECTORY_SEPARATOR) . '.php')) {
		if (is_file($file)) {
			include_once $file;
		}
	});
}

// installation checking data folder
if (APP_VERSION !== (is_file(APP_DATA_FOLDER_PATH.'INSTALLED') ? file_get_contents(APP_DATA_FOLDER_PATH.'INSTALLED') : '')
 || !is_dir(APP_PRIVATE_DATA))
{
	include __DIR__ . '/setup.php';
}

require_once __DIR__ . '/app/libraries/snappymail/integrity.php';
$sPhpVersionError = \SnappyMail\Integrity::phpVersion();
if ($sPhpVersionError) {
	http_response_code(503);
	if (!headers_sent()) {
		header('Content-Type: text/plain; charset=utf-8');
	}
	echo $sPhpVersionError;
	exit(1);
}

mb_internal_encoding('UTF-8');
mb_language('uni');

if ($petujaNativeMode) {
	$sSalt = $petujaFreshSalt;
	if (null === $sSalt) {
		$sSalt = '<'.'?php //'.bin2hex(random_bytes(48));
		$petujaSaltHandle = @fopen($petujaSaltPath, 'x+b');
		if (!$petujaSaltHandle || fwrite($petujaSaltHandle, $sSalt) !== strlen($sSalt)
			|| !fflush($petujaSaltHandle) || !function_exists('fsync') || !fsync($petujaSaltHandle)) {
			$petujaFail();
		}
		fclose($petujaSaltHandle);
		if (!$petujaPrivateFile($petujaSaltPath, @lstat($petujaSaltPath))
			|| !$petujaSyncDirectory($petujaDataRoot)) $petujaFail();
	}
} else {
	$sSalt = is_file(APP_DATA_FOLDER_PATH.'SALT.php') ? trim(file_get_contents(APP_DATA_FOLDER_PATH.'SALT.php')) : '';
	if (!$sSalt) {
		// random salt
		$sSalt = '<'.'?php //'.bin2hex(random_bytes(48));
		file_put_contents(APP_DATA_FOLDER_PATH.'SALT.php', $sSalt);
	}
}
define('APP_SALT', md5($sSalt.APP_PRIVATE_DATA_NAME.$sSalt));

if ($petujaNativeMode) {
	flock($petujaInitLock, LOCK_UN);
	fclose($petujaInitLock);
	unset($petujaInitLock, $petujaFail, $petujaPrivateFile, $petujaSyncDirectory, $petujaDataRoot,
		$petujaMarkerPath, $petujaLockPath, $petujaMarker, $petujaMarkerStat, $petujaLockStat,
		$petujaOpenStat, $petujaEntries, $petujaSaltPath, $petujaSaltStat, $petujaFreshSalt,
		$petujaMarkerHandle, $petujaSaltHandle);
}
unset($petujaNativeMode);

unset($sSalt, $sData);

if (!isset($_SERVER['HTTP_USER_AGENT'])) {
	$_SERVER['HTTP_USER_AGENT'] = '';
}

if (MailSo\Base\Http::SingletonInstance()->IsSecure()) {
	$_SERVER['HTTPS'] = 'on';
} else {
	unset($_SERVER['HTTPS']);
}
if (isset($_SERVER['HTTPS']) && !headers_sent()) {
	header('Strict-Transport-Security: max-age=31536000');
}

if (empty($_ENV['SNAPPYMAIL_INCLUDE_AS_API'])) {
	RainLoop\Service::Handle();
}
