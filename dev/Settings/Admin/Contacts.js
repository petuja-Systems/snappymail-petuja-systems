import ko from 'ko';

import { SaveSettingStatus } from 'Common/Enums';
import { SettingsGet } from 'Common/Globals';
import { getErrorMessage } from 'Common/Translator';
import { defaultOptionsAfterRender } from 'Common/Utils';
import { addObservablesTo, koComputable } from 'External/ko';

import Remote from 'Remote/Admin/Fetch';
import { decorateKoCommands } from 'Knoin/Knoin';
import { AbstractViewSettings } from 'Knoin/AbstractViews';

export class AdminSettingsContacts extends AbstractViewSettings {
	constructor() {
		super();
		this.defaultOptionsAfterRender = defaultOptionsAfterRender;

		this.addSetting('contactsPdoDsn');
		this.addSetting('contactsPdoUser');
		this.addSetting('contactsPdoPassword');
		addObservablesTo(this, {
			contactsPdoType: SettingsGet('contactsPdoType'),
			contactsPdoTypeTrigger: SaveSettingStatus.Idle,
			savedType: SettingsGet('contactsPdoType')
		});
		// The type counts for all users at once, a server needs the connection data first
		this.typeSaved = koComputable(() => this.savedType() === this.contactsPdoType());
		this.contactsPdoType.subscribe(value => {
			this.testContactsSuccess(false);
			this.testContactsError(false);
			this.testContactsErrorMessage('');
			'sqlite' === value && value !== this.savedType() && this.saveType();
		});

		this.addSettings(['contactsEnable','contactsSync']);

		this.addSetting('contactsMySQLSSLCA');
		this.addSetting('contactsMySQLSSLVerify');
		this.addSetting('contactsMySQLSSLCiphers');

		this.addSetting('contactsSQLiteGlobal');

		addObservablesTo(this, {
			testing: false,
			testContactsSuccess: false,
			testContactsError: false,
			testContactsErrorMessage: ''
		});

		this.addSetting('contactsSuggestionsLimit');

		const supportedTypes = SettingsGet('supportedPdoDrivers') || [],
			types = [{
				id:'sqlite',
				name:'SQLite'
			},{
				id:'mysql',
				name:'MySQL'
			},{
				id:'pgsql',
				name:'PostgreSQL'
			}].filter(type => supportedTypes.includes(type.id));

		this.contactsSupported = 0 < types.length;

		this.contactsTypesOptions = types;

		this.mainContactsType = ko
			.computed({
				read: this.contactsPdoType,
				write: value => {
					if (value !== this.contactsPdoType()) {
						if (supportedTypes.includes(value)) {
							this.contactsPdoType(value);
						} else if (types.length) {
							this.contactsPdoType('');
						}
					} else {
						this.contactsPdoType.valueHasMutated();
					}
				}
			})
			.extend({ notify: 'always' });

		decorateKoCommands(this, {
			testContactsCommand: self => self.contactsPdoDsn() && self.contactsPdoUser()
		});
	}

	saveType() {
		const type = this.contactsPdoType(),
			data = { contactsPdoType: type };
		if ('sqlite' !== type) {
			data.contactsPdoDsn = this.contactsPdoDsn();
			data.contactsPdoUser = this.contactsPdoUser();
			data.contactsPdoPassword = this.contactsPdoPassword();
		}
		this.contactsPdoTypeTrigger(SaveSettingStatus.Saving);
		Remote.request('AdminSettingsUpdate', (iError, data) => {
			this.contactsPdoTypeTrigger(iError ? SaveSettingStatus.Failed : SaveSettingStatus.Success);
			setTimeout(() => this.contactsPdoTypeTrigger(SaveSettingStatus.Idle), 1000);
			iError ? alert(getErrorMessage(iError, data)) : this.savedType(type);
		}, data);
	}

	testContactsCommand() {
		this.testContactsSuccess(false);
		this.testContactsError(false);
		this.testContactsErrorMessage('');
		this.testing(true);

		Remote.request('AdminContactsTest',
			(iError, data) => {
				this.testContactsSuccess(false);
				this.testContactsError(false);
				this.testContactsErrorMessage('');

				if (!iError && data.Result.Result) {
					this.testContactsSuccess(true);
					this.typeSaved() || this.saveType();
				} else {
					this.testContactsError(true);
					this.testContactsErrorMessage(data?.Result?.Message || '');
				}

				this.testing(false);
			}, {
				PdoType: this.contactsPdoType(),
				PdoDsn: this.contactsPdoDsn(),
				PdoUser: this.contactsPdoUser(),
				PdoPassword: this.contactsPdoPassword(),
				MySQLSSLCA: this.contactsMySQLSSLCA(),
				MySQLSSLVerify: this.contactsMySQLSSLVerify(),
				MySQLSSLCiphers: this.contactsMySQLSSLCiphers(),
				SQLiteGlobal: this.contactsSQLiteGlobal()
			}
		);
	}

	onShow() {
		this.testContactsSuccess(false);
		this.testContactsError(false);
		this.testContactsErrorMessage('');
	}
}
