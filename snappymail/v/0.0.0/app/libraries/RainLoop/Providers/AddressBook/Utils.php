<?php

namespace RainLoop\Providers\AddressBook;

use Sabre\VObject\Component\VCard;

class Utils
{
	/**
	 * Column names without spaces and punctuation, as written by this product, Google, Outlook and Thunderbird.
	 * A number is a part of the name, otherwise: property, type or part, part of the address.
	 */
	private static $aMap = array(
		'name'                => 'FN',
		'fullname'            => 'FN',
		'displayname'         => 'FN',
		'anzeigename'         => 'FN',
		'last'                => 0,
		'lastname'            => 0,
		'familyname'          => 0,
		'nachname'            => 0,
		'givenname'           => 1,
		'first'               => 1,
		'firstname'           => 1,
		'vorname'             => 1,
		'middle'              => 2,
		'middlename'          => 2,
		'additionalname'      => 2,
		'weiterevornamen'     => 2,
		'prefix'              => 3,
		'nameprefix'          => 3,
		'anrede'              => 3,
		'suffix'              => 4,
		'namesuffix'          => 4,
		'shortname'           => 'NICKNAME',
		'nickname'            => 'NICKNAME',
		'spitzname'           => 'NICKNAME',
		'birthday'            => 'BDAY',
		'geburtstag'          => 'BDAY',
		'birthyear'           => array('BIRTH', 'Y'),
		'birthmonth'          => array('BIRTH', 'M'),
		'geburtsjahr'         => array('BIRTH', 'Y'),
		'geburtsmonat'        => array('BIRTH', 'M'),

		'mobile'              => array('TEL', 'CELL'),
		'mobilephone'         => array('TEL', 'CELL'),
		'mobilenumber'        => array('TEL', 'CELL'),
		'mobiltelefon'        => array('TEL', 'CELL'),
		'mobiltelnr'          => array('TEL', 'CELL'),

		'businessemail'       => array('EMAIL', 'WORK'),
		'businessemail2'      => array('EMAIL', 'WORK'),
		'businessemail3'      => array('EMAIL', 'WORK'),
		'businessphone'       => array('TEL', 'WORK'),
		'businessphone2'      => array('TEL', 'WORK'),
		'businessphone3'      => array('TEL', 'WORK'),
		'businessmobile'      => array('TEL', 'WORK,CELL'),
		'businessmobilephone' => array('TEL', 'WORK,CELL'),
		'businessfax'         => array('TEL', 'WORK,FAX'),
		'businessweb'         => array('URL', 'WORK'),
		'businesswebpage'     => array('URL', 'WORK'),
		'businesswebsite'     => array('URL', 'WORK'),
		'companyphone'        => array('TEL', 'WORK'),
		'companymainphone'    => array('TEL', 'WORK'),
		'workphone'           => array('TEL', 'WORK'),
		'teldienstlich'       => array('TEL', 'WORK'),
		'telefongeschäftlich' => array('TEL', 'WORK'),
		'telefongeschäftlich2' => array('TEL', 'WORK'),
		'telefonfirma'        => array('TEL', 'WORK'),
		'faxgeschäftlich'     => array('TEL', 'WORK,FAX'),

		'primaryphone'        => array('TEL', 'PREF,HOME'),
		'homephone'           => array('TEL', 'HOME'),
		'homephone2'          => array('TEL', 'HOME'),
		'homephone3'          => array('TEL', 'HOME'),
		'homefax'             => array('TEL', 'HOME,FAX'),
		'telprivat'           => array('TEL', 'HOME'),
		'telefonprivat'       => array('TEL', 'HOME'),
		'telefonprivat2'      => array('TEL', 'HOME'),
		'faxprivat'           => array('TEL', 'HOME,FAX'),
		'faxnumber'           => array('TEL', 'FAX'),
		'faxnummer'           => array('TEL', 'FAX'),
		'pager'               => array('TEL', 'PAGER'),
		'pagernumber'         => array('TEL', 'PAGER'),
		'pagernummer'         => array('TEL', 'PAGER'),
		// Without a type of their own, the same address in another column names it
		'email'               => array('EMAIL', ''),
		'emailaddress'        => array('EMAIL', ''),
		'emailadresse'        => array('EMAIL', ''),
		'email2'              => array('EMAIL', 'HOME'),
		'email3'              => array('EMAIL', 'HOME'),
		'homeemail'           => array('EMAIL', 'HOME'),
		'homeemail2'          => array('EMAIL', 'HOME'),
		'homeemail3'          => array('EMAIL', 'HOME'),
		'primaryemail'        => array('EMAIL', 'HOME'),
		'primaryemail2'       => array('EMAIL', 'HOME'),
		'primaryemail3'       => array('EMAIL', 'HOME'),
		'primäreemailadresse' => array('EMAIL', 'HOME'),
		'secondaryemail'      => array('EMAIL', 'HOME'),
		'sekundäreemailadresse' => array('EMAIL', 'HOME'),
		'email2address'       => array('EMAIL', 'HOME'),
		'email2adresse'       => array('EMAIL', 'HOME'),
		'email3address'       => array('EMAIL', 'HOME'),
		'email3adresse'       => array('EMAIL', 'HOME'),
		'personalemail'       => array('EMAIL', 'HOME'),
		'personalemail2'      => array('EMAIL', 'HOME'),
		'personalemail3'      => array('EMAIL', 'HOME'),
		'personalwebsite'     => array('URL', 'HOME'),

		'otheremail'          => 'EMAIL',
		'otherphone'          => 'TEL',
		'haupttelefon'        => 'TEL',
		'weiterestelefon'     => 'TEL',
		'notes'               => 'NOTE',
		'notizen'             => 'NOTE',
		'web'                 => 'URL',
		'webpage'             => 'URL',
		'webpage1'            => 'URL',
		'webpage2'            => 'URL',
		'website'             => 'URL',
		'webseite'            => 'URL',
		'webseite1'           => 'URL',
		'webseite2'           => 'URL',

		'org'                 => array('ORG', 0),
		'company'             => array('ORG', 0),
		'firma'               => array('ORG', 0),
		'organization'        => array('ORG', 0),
		'organisation'        => array('ORG', 0),
		'organizationname'    => array('ORG', 0),
		'organization1name'   => array('ORG', 0),
		'department'          => array('ORG', 1),
		'abteilung'           => array('ORG', 1),
		'organizationdepartment' => array('ORG', 1),
		'organization1department' => array('ORG', 1),
		'jobtitle'            => 'TITLE',
		'position'            => 'TITLE',
		'arbeitstitel'        => 'TITLE',
		'organizationtitle'   => 'TITLE',
		'organization1title'  => 'TITLE'
	);

	/** Parts of an address, for English and German columns */
	private static $aAddressParts = array(
		'pobox' => 0, 'postfach' => 0, 'extendedaddress' => 1,
		'street' => 2, 'street2' => 2, 'street3' => 2, 'address' => 2, 'address2' => 2,
		'straße' => 2, 'straße2' => 2, 'straße3' => 2, 'adresse' => 2, 'adresse2' => 2,
		'city' => 3, 'ort' => 3,
		'state' => 4, 'region' => 4, 'bundesland' => 4, 'bundeslandkanton' => 4,
		'postalcode' => 5, 'zipcode' => 5, 'postleitzahl' => 5, 'plz' => 5,
		'country' => 6, 'countryregion' => 6, 'land' => 6, 'landregion' => 6
	);

	private static function utf8(?string $sValue) : string
	{
		// Outlook writes the character set of Windows
		return \mb_check_encoding($sValue ?? '', 'UTF-8') ? ($sValue ?? '') : \mb_convert_encoding($sValue, 'UTF-8', 'Windows-1252');
	}

	/** What each column holds, null when it is not known */
	private static function csvColumns(array $aHeaders) : array
	{
		$aNames = \array_map(static fn($sName) => \mb_strtolower(\preg_replace('/[^\p{L}\p{N}]+/u', '', static::utf8($sName))), $aHeaders);
		// "Title" is the full name in our own export, the form of address in Outlook and otherwise the position
		$mTitle = \in_array('displayname', $aNames) ? null : (\in_array('suffix', $aNames) ? 3 : 'TITLE');
		$bBirthYear = \array_intersect(['birthyear', 'geburtsjahr'], $aNames);
		return \array_map(static function ($sName) use ($mTitle, $bBirthYear) {
			if ('title' === $sName) {
				return $mTitle;
			}
			if ($bBirthYear && \in_array($sName, ['birthday', 'geburtstag'])) {
				return array('BIRTH', 'D');
			}
			if (isset(static::$aMap[$sName])) {
				return static::$aMap[$sName];
			}
			// Google: "E-mail 1 - Value"
			if (\preg_match('/^(email|phone|website)\d+value$/', $sName, $aMatch)) {
				return ['email' => 'EMAIL', 'phone' => 'TEL', 'website' => 'URL'][$aMatch[1]];
			}
			if (\preg_match('/^address(\d+)(.+)$/', $sName, $aMatch) && isset(static::$aAddressParts[$aMatch[2]])) {
				return array('ADR', $aMatch[1], static::$aAddressParts[$aMatch[2]]);
			}
			// "Business Street", "Straße geschäftlich 2", "Privat: Ort"
			foreach (['WORK' => 'business|work|dienstlich|geschäftlich', 'HOME' => 'home|privat'] as $sType => $sWords) {
				if (\preg_match("/^(.*)(?:{$sWords})(.*)$/u", $sName, $aMatch) && isset(static::$aAddressParts[$aMatch[1] . $aMatch[2]])) {
					return array('ADR', $sType, static::$aAddressParts[$aMatch[1] . $aMatch[2]]);
				}
			}
			$sName = \strtoupper($sName);
			return \array_key_exists($sName, VCard::$propertyMap)
				&& !\in_array($sName, ['N', 'ADR', 'PHOTO', 'LOGO', 'SOUND', 'KEY', 'VERSION', 'REV', 'PRODID']) ? $sName : null;
		}, $aNames);
	}

	/** A date as in vCard, empty when it is not known what is meant */
	private static function csvDate(string $sValue) : string
	{
		$iDay = $iMonth = $iYear = 0;
		if (\preg_match('/^(\d{4})-?(\d\d)-?(\d\d)(?:T.*)?$/', $sValue, $aMatch)) {
			[, $iYear, $iMonth, $iDay] = $aMatch;
		} else if (\preg_match('/^--(\d\d)-?(\d\d)$/', $sValue, $aMatch)) {
			[, $iMonth, $iDay] = $aMatch;
		} else if (\preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $sValue, $aMatch)) {
			[, $iDay, $iMonth, $iYear] = $aMatch;
		} else if (\preg_match('~^(\d{1,2})/(\d{1,2})/(\d{4})$~', $sValue, $aMatch)) {
			[, $iMonth, $iDay, $iYear] = $aMatch;
			if (12 < $iMonth) {
				[$iMonth, $iDay] = [$iDay, $iMonth];
			}
		}
		return \checkdate((int) $iMonth, (int) $iDay, (int) $iYear ?: 2000)
			? ((int) $iYear ? \sprintf('%04d%02d%02d', $iYear, $iMonth, $iDay) : \sprintf('--%02d%02d', $iMonth, $iDay)) : '';
	}

	/**
	 * @param bool $bReachable set to false when no column with addresses or phone numbers was recognized
	 */
	public static function CsvStreamToContacts(/*resource*/ $rFile, string $sDelimiter = '', bool &$bReachable = true) : iterable
	{
		$iStart = \ftell($rFile);
		if ("\xEF\xBB\xBF" === \fread($rFile, 3)) {
			$iStart += 3;
		}
		// The delimiter is the one that gives the most known columns
		$aHeaders = array();
		$iKnown = 0;
		foreach ('' === $sDelimiter ? [',', ';', "\t"] : [$sDelimiter] as $sTry) {
			\fseek($rFile, $iStart);
			$aTry = static::csvColumns(\fgetcsv($rFile, null, $sTry, '"', '') ?: []);
			$iTry = \count(\array_filter($aTry, static fn($mColumn) => null !== $mColumn));
			if ($iTry > $iKnown) {
				$iKnown = $iTry;
				$aHeaders = $aTry;
				$sDelimiter = $sTry;
			}
		}
		$aProperties = \array_map(static fn($mColumn) => \is_array($mColumn) ? $mColumn[0] : $mColumn, $aHeaders);
		$bReachable = (bool) \array_intersect(['EMAIL', 'TEL'], \array_filter($aProperties, 'is_string'));
		if (2 > \count($aHeaders) || !$iKnown || (2 > $iKnown && !$bReachable && !\in_array('FN', $aProperties, true))) {
			return;
		}
		\fseek($rFile, $iStart);
		\fgetcsv($rFile, null, $sDelimiter, '"', '');

		while (false !== ($mRow = \fgetcsv($rFile, null, $sDelimiter, '"', ''))) {
			\MailSo\Base\Utils::ResetTimeLimit();
			$oVCard = static::csvRowToVCard($aHeaders, $mRow);
			if ($oVCard) {
				$oContact = new Classes\Contact();
				$oContact->setVCard($oVCard);
				yield $oContact;
			}
		}
	}

	private static function csvRowToVCard(array $aHeaders, array $aRow) : ?VCard
	{
		$oVCard = new VCard;
		$aName = ['','','','',''];
		$aOrg = ['', ''];
		$aBirth = $aAddresses = $aReach = array();
		$bEmpty = true;
		foreach ($aRow as $iIndex => $sValue) {
			$mColumn = $aHeaders[$iIndex] ?? null;
			$sValue = \trim(static::utf8($sValue));
			// The export marks what a spreadsheet would run as a formula
			$sValue = \preg_replace('/^\'(?=[\p{Z}\p{Cc}\p{Cf}]*[=+\-@])/u', '', $sValue);
			if (null === $mColumn || '' === $sValue) {
				continue;
			}
			$bEmpty = false;
			[$mName, $mType, $mPart] = (array) $mColumn + [1 => '', 2 => 0];
			if (\is_int($mName)) {
				$aName[$mName] = $sValue;
			} else if ('ORG' === $mName) {
				$aOrg[$mType] = $sValue;
			} else if ('BIRTH' === $mName) {
				$aBirth[$mType] = (int) $sValue;
			} else if ('BDAY' === $mName) {
				$aBirth = $sValue;
			} else if ('ADR' === $mName) {
				$aAddresses[$mType][$mPart][] = $sValue;
			} else if (\in_array($mName, ['EMAIL', 'TEL', 'URL'])) {
				// Google puts several values into one column
				foreach (\explode(' ::: ', $sValue) as $sItem) {
					$sKey = \mb_strtolower($sItem);
					if (empty($aReach[$mName][$sKey][1])) {
						$aReach[$mName][$sKey] = [$sItem, $mType];
					}
				}
			} else if (\in_array($mName, ['FN', 'NICKNAME', 'TITLE'])) {
				$oVCard->$mName = $sValue;
			} else {
				$oVCard->add($mName, $sValue);
			}
		}
		if ($bEmpty) {
			return null;
		}
		if ('' !== \implode('', $aName)) {
			$oVCard->N = $aName;
			if (!isset($oVCard->FN)) {
				$oVCard->FN = \implode(' ', \array_filter([$aName[3], $aName[1], $aName[2], $aName[0], $aName[4]], 'strlen'));
			}
		}
		if ('' !== \implode('', $aOrg)) {
			$oVCard->add('ORG', '' === $aOrg[1] ? [$aOrg[0]] : $aOrg);
		}
		foreach ($aReach as $sName => $aItems) {
			foreach ($aItems as [$sItem, $sType]) {
				$sType = $sType ?: ('EMAIL' === $sName ? 'HOME' : '');
				$oVCard->add($sName, $sItem, $sType ? ['type' => \explode(',', $sType)] : []);
			}
		}
		foreach ($aAddresses as $sType => $aParts) {
			$oVCard->add('ADR',
				\array_map(static fn($iPart) => \implode("\n", $aParts[$iPart] ?? []), \range(0, 6)),
				\is_string($sType) ? ['type' => $sType] : []
			);
		}
		$sDate = static::csvDate(\is_string($aBirth) ? $aBirth
			: \sprintf(empty($aBirth['Y']) ? '--%2$02d-%3$02d' : '%04d-%02d-%02d', $aBirth['Y'] ?? 0, $aBirth['M'] ?? 0, $aBirth['D'] ?? 0));
		if ($sDate) {
			$oVCard->add('BDAY', $sDate);
		} else if (\is_string($aBirth) && \preg_match('~[1-9]\S*[./ -].*[1-9]~', $aBirth)) {
			// Not understood, but not lost
			$oVCard->NOTE = \trim($oVCard->NOTE . "\n" . $aBirth);
		}
		return $oVCard;
	}

	public static function VCardToCsv($stream, VCard $oVCard, bool $bWithHeader = false)/* : int|false*/
	{
		$aData = array();
		if ($bWithHeader) {
			\fputcsv($stream, array(
				'Title', 'First Name', 'Middle Name', 'Last Name', 'Nick Name', 'Display Name',
				'Company', 'Department', 'Job Title', 'Office Location',
				'E-mail Address', 'Notes', 'Web Page', 'Birthday', 'Mobile Phone',
				'Home Email', 'Home Phone',
				'Home Street', 'Home City', 'Home State', 'Home Postal Code', 'Home Country',
				'Business Email', 'Business Phone',
				'Business Street', 'Business City', 'Business State', 'Business Postal Code', 'Business Country'
			), ',', '"', '');
		}

		$aName = isset($oVCard->N) ? $oVCard->N->getParts() : ['','','','',''];

		$aOrg = isset($oVCard->ORG) ? $oVCard->ORG->getParts() : [];

		$adrHome = $oVCard->getByType('ADR', 'HOME');
		$adrHome = $adrHome ? $adrHome->getParts() : ['','','','','','',''];

		$adrWork = $oVCard->getByType('ADR', 'WORK');
		$adrWork = $adrWork ? $adrWork->getParts() : ['','','','','','',''];

		$aData = array(
			(string) $oVCard->FN,       // Title
			$aName[1],                  // First Name
			$aName[2],                  // Middle Name
			$aName[0],                  // Last Name
			(string) $oVCard->NICKNAME, // Nick Name
			(string) $oVCard->FN,       // Display Name
			(string) ($aOrg[0] ?? ''),  // Company
			(string) ($aOrg[1] ?? ''),  // Department
			(string) $oVCard->TITLE,    // Job Title
			'',                         // Office Location
			(string) $oVCard->EMAIL,    // E-mail Address
			(string) $oVCard->NOTE,     // Notes
			(string) $oVCard->URL,      // Web Page
			(string) $oVCard->BDAY,     // Birthday
			(string) $oVCard->getByType('TEL', 'CELL'),   // Mobile Phone
			// Home
			(string) $oVCard->getByType('EMAIL', 'HOME'), // Email
			(string) $oVCard->getByType('TEL', 'HOME'),   // Phone
			\trim($adrHome[1]."\n".$adrHome[2]), // extended address + street address
			$adrHome[3],                // City
			$adrHome[4],                // State
			$adrHome[5],                // Postal Code
			$adrHome[6],                // Country
			// Business
			(string) $oVCard->getByType('EMAIL', 'WORK'), // Email
			(string) $oVCard->getByType('TEL', 'WORK'),   // Phone
			\trim($adrWork[1]."\n".$adrWork[2]), // extended address + street address
			$adrWork[3],                // City
			$adrWork[4],                // State
			$adrWork[5],                // Postal Code
			$adrWork[6]                 // Country
		);
		foreach ($aData as $iIndex => $mValue) {
			// Keep native CSV coercion for legacy structured array components.
			if (!\is_array($mValue)) {
				$sValue = (string) $mValue;
				// Mark text before any whitespace/control/format prefix; matcher errors fail closed.
				$aData[$iIndex] = 0 !== \preg_match('/\A[\p{Z}\p{Cc}\p{Cf}]*[=+\-@]/u', $sValue)
					? "'" . $sValue : $sValue;
			}
		}
		return \fputcsv($stream, $aData, ',', '"', '');
	}

	/**
	 * Yields null for a card that can't be read
	 */
	public static function VcfStreamToContacts(/*resource*/ $rFile) : iterable
	{
		$oVCardSplitter = new \Sabre\VObject\Splitter\VCard($rFile,
			\Sabre\VObject\Reader::OPTION_FORGIVING | \Sabre\VObject\Reader::OPTION_IGNORE_INVALID_LINES
		);
		$bBroken = false;
		while (true) {
			\MailSo\Base\Utils::ResetTimeLimit();
			try {
				$oVCard = $oVCardSplitter->getNext();
			} catch (\Sabre\VObject\ParseException $oException) {
				// The parser reports the rest of the same card line by line
				if (!$bBroken) {
					$bBroken = true;
					yield null;
				}
				if (\feof($rFile)) {
					return;
				}
				continue;
			}
			if (!$oVCard) {
				return;
			}
			$bBroken = false;
			$oContact = new Classes\Contact();
			$oContact->setVCard($oVCard);
			yield $oContact;
		}
	}
/*
	public static function QrCode(string $sVcfData) : string
	{
		MECARD:N:djmaze;ORG:SnappyMail;TEL:+31012345678;URL:https\://snappymail.eu;EMAIL:info@snappymail.eu;ADR:address line;;
		VCARD
	}
*/
}
