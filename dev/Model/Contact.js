import { AbstractModel } from 'Knoin/AbstractModel';
import { addObservablesTo, addComputablesTo } from 'External/ko';

import { JCard } from 'DAV/JCard';
//import { VCardProperty } from 'DAV/VCardProperty';

const nProps = [
	'surName',
	'givenName',
	'middleName',
	'namePrefix',
	'nameSuffix'
];

/*
const propertyMap = [
	// vCard 2.1 properties and up
	'N' => 'Text',
	'FN' => 'FlatText',
	'PHOTO' => 'Binary',
	'BDAY' => 'DateAndOrTime',
	'ADR' => 'Text',
	'TEL' => 'FlatText',
	'EMAIL' => 'FlatText',
	'GEO' => 'FlatText',
	'TITLE' => 'FlatText',
	'ROLE' => 'FlatText',
	'LOGO' => 'Binary',
	'ORG' => 'Text',
	'NOTE' => 'FlatText',
	'REV' => 'TimeStamp',
	'SOUND' => 'FlatText',
	'URL' => 'Uri',
	'UID' => 'FlatText',
	'VERSION' => 'FlatText',
	'KEY' => 'FlatText', // <uri>data:application/pgp-keys;base64,AZaz09==</uri>
	'TZ' => 'Text',

	// vCard 3.0 properties
	'CATEGORIES' => 'Text',
	'SORT-STRING' => 'FlatText',
	'PRODID' => 'FlatText',
	'NICKNAME' => 'Text',

	// rfc2739 properties
	'FBURL' => 'Uri',
	'CAPURI' => 'Uri',
	'CALURI' => 'Uri',
	'CALADRURI' => 'Uri',

	// rfc4770 properties
	'IMPP' => 'Uri',

	// vCard 4.0 properties
	'SOURCE' => 'Uri',
	'XML' => 'FlatText',
	'ANNIVERSARY' => 'DateAndOrTime',
	'CLIENTPIDMAP' => 'Text',
	'LANG' => 'LanguageTag',
	'GENDER' => 'Text',
	'KIND' => 'FlatText',
	'MEMBER' => 'Uri',
	'RELATED' => 'Uri',

	// rfc6474 properties
	'BIRTHPLACE' => 'FlatText',
	'DEATHPLACE' => 'FlatText',
	'DEATHDATE' => 'DateAndOrTime',

	// rfc6715 properties
	'EXPERTISE' => 'FlatText',
	'HOBBY' => 'FlatText',
	'INTEREST' => 'FlatText',
	'ORG-DIRECTORY' => 'FlatText
];
*/

export class ContactModel extends AbstractModel {
	constructor() {
		super();

		this.jCard = ['vcard',[]];
		// Tells the server which state of the contact the form shows
		this.version = '';

		addObservablesTo(this, {
			// Also used by Selector
			focused: false,
			selected: false,
			checked: false,
			sendToAll: true,

			deleted: false,
			readOnly: false,

			id: 0,
			// The name the card itself shows, it can exist without a first and last name
			formattedName: '',
			onlyFormattedName: false,
			givenName:  '', // FirstName
			surName:    '', // LastName
			middleName: '', // MiddleName
			namePrefix: '', // NamePrefix
			nameSuffix: '',  // NameSuffix
			nickname: null,
			note: null,

			// Business
			org: '',
			department: '',
			title: '',

			// Crypto
			encryptpref: 'Ask',
			signpref: 'Ask'
		});
//		this.email = koArrayWithDestroy();
		this.email = ko.observableArray();
		this.tel   = ko.observableArray();
		this.url   = ko.observableArray();
		this.adr   = ko.observableArray();

		addComputablesTo(this, {
			fullName: () => [this.namePrefix(), this.givenName(), this.middleName(), this.surName()].join(' ').trim(),

			display: () => {
				let a = this.fullName(),
					b = this.email()[0]?.value(),
					c = this.nickname();
				return a || this.formattedName() || this.org() || b || c;
			}
/*
			fullName: {
				read: () => this.givenName() + " " + this.surName(),
				write: value => {
					this.jCard.set('fn', value/*, params, group* /)
				}
			}
*/
		});

		this.savedJSON = this.toJSON().jCard;
	}

	/**
	 * @static
	 * @param {jCard} json
	 * @returns {?ContactModel}
	 */
	static reviveFromJson(json) {
		const contact = super.reviveFromJson(json);
		if (contact) {
			let jCard = new JCard(json.jCard),
				props = jCard.getOne('fn')?.value;
			contact.formattedName(props ? String(props) : '');

			props = jCard.getOne('n')?.value;
			props && props.forEach((value, index) =>
				value && contact[nProps[index]](value)
			);

			contact.onlyFormattedName(!contact.fullName());

			['nickname', 'note', 'title'].forEach(field => {
				props = jCard.getOne(field);
				props && contact[field](props.value);
			});

			if ((props = jCard.getOne('org')?.value)) {
				props = [].concat(props);
				contact.org(props[0]);
				contact.department(props[1] || '');
			}

			['email', 'tel', 'url'].forEach(field => {
				props = jCard.get(field);
				props && props.forEach((prop, index) => {
					contact[field].push({
						value: ko.observable(prop.value),
						// Position in the jCard, to change this property and nothing else of it
						index
//						type: prop.params.type
					});
				});
			});

			props = jCard.get('adr');
			props && props.forEach(prop => {
				contact.adr.push({
					street: ko.observable(prop.value[2]),
					street_ext: ko.observable(prop.value[1]),
					locality: ko.observable(prop.value[3]),
					region: ko.observable(prop.value[4]),
					postcode: ko.observable(prop.value[5]),
					pobox: ko.observable(prop.value[0]),
					country: ko.observable(prop.value[6]),
					preferred: ko.observable(prop.params.pref),
					type: ko.observable(prop.params.type) // HOME | WORK
				});
			});

			props = jCard.getOne('x-crypto');
			contact.signpref(props?.params.signpref || 'Ask');
			contact.encryptpref(props?.params.encryptpref || 'Ask');
//			contact.encryptpref(props?.params.allowed || 'PGP/INLINE,PGP/MIME,S/MIME,S/MIMEOpaque');

			contact.setSaved(json.jCard);
		}
		return contact;
	}

	addEmail() {
		// home, work
		this.email.push({
			value: ko.observable('')
//			type: prop.params.type
		});

		if (this.sendToAllDisplayStatus())
			document.getElementById('send-to-all').style.display = 'block';
	}

	addTel() {
		// home, work, text, voice, fax, cell, video, pager, textphone, iana-token, x-name
		this.tel.push({
			value: ko.observable('')
//			type: prop.params.type
		});
	}

	addUrl() {
		// home, work
		this.url.push({
			value: ko.observable('')
//			type: prop.params.type
		});
	}

	addNickname() {
		// home, work
		this.nickname() || this.nickname('');
	}

	addNote() {
		this.note() || this.note('');
	}

	hasChanges()
	{
		return this.toJSON().jCard !== this.savedJSON;
	}

	setSaved(jCard)
	{
		this.jCard = jCard;
		this.savedJSON = this.toJSON().jCard;
	}

	/**
	 * The server has stored what toJSON() returned
	 */
	stored(json)
	{
		['email', 'tel', 'url'].forEach(field => this[field].forEach(item => item.index = item.nextIndex));
		this.jCard = JSON.parse(json);
		this.savedJSON = json;
		this.formattedName(String(new JCard(this.jCard).getOne('fn')?.value || ''));
	}

	toJSON()
	{
		let jCard = new JCard(this.jCard);
		// Only change what the user has changed, a card can hold more than this form shows
		const setOne = (field, value) => {
			const prop = jCard.getOne(field);
			if (prop) {
				value ? (prop.value = value) : jCard.remove(prop);
			} else if (value) {
				jCard.set(field, value/*, params, group*/);
			}
		};

		let names = nProps.map(name => this[name]()),
			old = [].concat(jCard.getOne('n')?.value ?? []);
		if (names.some((name, i) => String(name ?? '') !== String(old[i] ?? ''))) {
			setOne('n', names);
			jCard.parseFullName({set:true});
		} else if (this.formattedName() && this.formattedName() !== String(jCard.getOne('fn')?.value ?? '')) {
			setOne('fn', this.formattedName());
		}

		['nickname', 'note', 'title'].forEach(field => setOne(field, this[field]()));

		old = [].concat(jCard.getOne('org')?.value ?? []);
		if (this.org() !== (old[0] || '') || this.department() !== (old[1] || '')) {
			let org = [this.org(), this.department(), ...old.slice(2)];
			while (org.length && !org[org.length - 1]) {
				org.pop();
			}
			setOne('org', this.org() || this.department() ? org : null);
		}

		['email', 'tel', 'url'].forEach(field => {
			const props = [...jCard.get(field)];
			let count = 0;
			this[field].forEach(item => {
				const value = item.value();
				let prop = props[item.index];
				if (!prop) {
					prop = value && jCard.add(field, value);
				} else if (value || !prop.value) {
					prop.value = value;
				} else {
					jCard.remove(prop);
					prop = null;
				}
				item.nextIndex = prop && prop.notEmpty() ? count++ : null;
			});
		});

		jCard.set('x-crypto', '', {
			allowed: 'PGP/INLINE,PGP/MIME,S/MIME,S/MIMEOpaque',
			signpref: this.signpref(),
			encryptpref: this.encryptpref()
		}, 'x-crypto');

		// Done by server
//		jCard.set('rev', '2022-05-21T10:59:52Z')

		return {
			uid: this.id,
			version: this.version,
			jCard: JSON.stringify(jCard)
		};
	}

	/**
	 * @return string
	 */
	lineAsCss() {
		return (this.selected() ? 'selected' : '')
			+ (this.deleted() ? ' deleted' : '')
			+ (this.checked() ? ' checked' : '')
			+ (this.focused() ? ' focused' : '');
	}

	sendToAllDisplayStatus() {
		return this.email.length > 1
	}

}
