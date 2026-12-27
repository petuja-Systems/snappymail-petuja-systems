import { Notifications } from 'Common/Enums';
import { SettingsGet, SettingsCapa } from 'Common/Globals';
import { getErrorMessage, i18n } from 'Common/Translator';
import { addObservablesTo, addSubscribablesTo, koComputable } from 'External/ko';

import Remote from 'Remote/Admin/Fetch';

import { decorateKoCommands } from 'Knoin/Knoin';
import { AbstractViewSettings, saveOnChange } from 'Knoin/AbstractViews';

// Stands for a stored secret
const STORED = '********';

export class AdminSettingsSecurity extends AbstractViewSettings {
	constructor() {
		super();

		this.addSettings(['proxyExternalImages', 'autoVerifySignatures', 'RequireTwoFactor']);

		this.weakPassword = rl.app.weakPassword;

		addObservablesTo(this, {
			adminLogin: SettingsGet('adminLogin'),
			adminLoginError: false,
			adminPassword: '',
			adminPasswordNew: '',
			adminPasswordNew2: '',
			adminPasswordNewError: false,
			adminTOTP: '',
			adminTOTPCode: '',
			adminTOTPError: false,

			saveError: false,
			saveErrorDesc: '',
			saveSuccess: false,

			viewQRCode: '',

			capaGnuPG: SettingsCapa('GnuPG'),
			capaOpenPGP: SettingsCapa('OpenPGP')
		});

		this.gnuPGversion = 'GnuPG v' + SettingsGet('gnupg');

		const reset = () => {
			this.saveError(false);
			this.saveSuccess(false);
			this.adminPasswordNewError(false);
		};

		addSubscribablesTo(this, {
			adminPassword: () => {
				this.saveError(false);
				this.saveSuccess(false);
			},

			adminLogin: () => this.adminLoginError(false),

			adminTOTPCode: () => this.adminTOTPError(false),

			adminTOTP: value => {
				this.adminTOTPCode('');
				if (/[A-Z2-7]{16,}/.test(value) && 0 == value.length * 5 % 8) {
					Remote.request('AdminQRCode', (iError, data) => {
						if (!iError) {
							this.viewQRCode(data.Result);
						}
					}, {
						'username': this.adminLogin(),
						'TOTP': this.adminTOTP()
					});
				} else {
					this.viewQRCode('');
				}
			},

			adminPasswordNew: reset,

			adminPasswordNew2: reset
		});

		saveOnChange(this.capaGnuPG, 'capaGnuPG');
		saveOnChange(this.capaOpenPGP, 'capaOpenPGP');

		this.adminTOTP(SettingsGet('adminTOTP'));
		this.adminTOTPNew = koComputable(() => this.adminTOTP() && STORED !== this.adminTOTP());

		decorateKoCommands(this, {
			saveAdminUserCommand: self => self.adminLogin().trim() && self.adminPassword()
		});
	}

	generateTOTP() {
		// 256 is a multiple of 32, so every character is equally likely
		this.adminTOTP([...crypto.getRandomValues(new Uint8Array(16))].map(
			byte => 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'[byte % 32]
		).join(''));
	}

	saveAdminUserCommand() {
		if (!this.adminLogin().trim()) {
			this.adminLoginError(true);
			return false;
		}

		if (this.adminPasswordNew() !== this.adminPasswordNew2()) {
			this.adminPasswordNewError(true);
			return false;
		}

		if (this.adminPasswordNew() && 8 > [...this.adminPasswordNew()].length) {
			this.adminPasswordNewError(true);
			this.saveError(true);
			this.saveErrorDesc(i18n('TAB_SECURITY/PASSWORD_TOO_SHORT'));
			return false;
		}

		this.saveError(false);
		this.saveSuccess(false);

		Remote.request('AdminPasswordUpdate', (iError, data) => {
			if (iError) {
				this.saveError(true);
				this.saveErrorDesc(getErrorMessage(iError, data));
				this.adminTOTPError(Notifications.InvalidInputArgument === iError);
			} else {
				this.adminPassword('');
				this.adminPasswordNew('');
				this.adminPasswordNew2('');
				// The server does not show a stored secret again
				this.adminTOTP() && this.adminTOTP(STORED);

				this.saveSuccess(true);

				this.weakPassword(!!data.Result.Weak);
			}
		}, {
			Login: this.adminLogin(),
			Password: this.adminPassword(),
			newPassword: this.adminPasswordNew(),
			TOTP: this.adminTOTP(),
			TOTPCode: this.adminTOTPCode()
		});

		return true;
	}

	onHide() {
		this.adminPassword('');
		this.adminPasswordNew('');
		this.adminPasswordNew2('');
	}
}
