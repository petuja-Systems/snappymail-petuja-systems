/**
 * OpenPGP.js
 */

import ko from 'ko';

import { arrayLength } from 'Common/Utils';
import { encodeHtml } from 'Common/HtmlEncoding';
import { bytesToString, stringToBytes } from 'Mime/Encoding';

import Remote from 'Remote/User/Fetch';

import { showScreenPopup } from 'Knoin/Knoin';
import { OpenPgpKeyPopupView } from 'View/Popup/OpenPgpKey';

import { Passphrases } from 'Storage/Passphrases';

import { baseCollator } from 'Common/Translator';

const
	loaded = () => !!window.openpgp,

	findOpenPGPKey = (keys, query/*, sign*/) =>
		keys.find(key =>
			key.for(query) || query == key.id || query == key.fingerprint
		),

	decryptKey = async (privateKey, btnTxt = 'SIGN') => {
		if (privateKey.key.isDecrypted()) {
			return privateKey.key;
		}
		const key = privateKey.id,
			pass = await Passphrases.ask(privateKey,
				'OpenPGP.js key<br>' + encodeHtml(key) + ' ' + encodeHtml(privateKey.emails[0]),
				'CRYPTO/'+btnTxt
			);
		if (pass) {
			const passphrase = pass.password,
				result = await openpgp.decryptKey({
					privateKey: privateKey.key,
					passphrase
				});
			result && pass.remember && Passphrases.handle(privateKey, passphrase);
			return result;
		}
	},

	/**
	 * OpenPGP.js returns every signature, also a bad one or one of another key.
	 * Only its promise "verified" tells: it rejects when the signature is not valid.
	 */
	checkSignatures = async (signatures, keys, sender) => {
		let error;
		for (const signature of signatures) try {
			await signature.verified;
			const key = keys.find(({ key }) => key.getKeys(signature.keyID).length);
			return { success: true, error: '', signer: key?.name(sender) };
		} catch (e) {
			error = e.message;
		}
		return { success: false, error };
	},

	collator = baseCollator(),
	sort = keys => keys.sort(
//		(a, b) => collator.compare(a.emails[0], b.emails[0]) || collator.compare(a.fingerprint, b.fingerprint)
		(a, b) => collator.compare(a.emails[0], b.emails[0]) || collator.compare(a.id, b.id)
	),
	dedup = keys => sort((keys || [])
		.filter((v, i, a) => a.findIndex(entry => entry.fingerprint == v.fingerprint) === i)
	),

	/**
	 * OpenPGP.js v5 removed the localStorage (keyring)
	 * This should be compatible with the old OpenPGP.js v2
	 */
	publicKeysItem = 'openpgp-public-keys',
	privateKeysItem = 'openpgp-private-keys',
	// Fingerprints of keys the user deleted, because the server still has a copy
	deletedKeysItem = 'openpgp-deleted-keys',
	storage = window.localStorage,
	deletedKeys = () => new Set(JSON.parse(storage.getItem(deletedKeysItem)) || []),
	storeDeletedKeys = keys => storage.setItem(deletedKeysItem, JSON.stringify([...keys])),
	loadOpenPgpKeys = async itemname => {
		let keys = [], key,
			armoredKeys = JSON.parse(storage.getItem(itemname)),
			i = arrayLength(armoredKeys);
		while (i--) try {
			key = await openpgp.readKey({armoredKey:armoredKeys[i]});
			key.err || keys.push(new OpenPgpKeyModel(armoredKeys[i], key));
		} catch (e) {
			console.error(e);
		}
		return keys;
	},
	storeOpenPgpKeys = (keys, section) => {
		let armoredKeys = keys.map(item => item.armor);
		if (armoredKeys.length) {
			storage.setItem(section, JSON.stringify(armoredKeys));
		} else {
			storage.removeItem(section);
		}
	};

class OpenPgpKeyModel {
	constructor(armor, key) {
		this.key = key;
		this.id = key.getKeyID().toHex().toUpperCase();
		this.fingerprint = key.getFingerprint();
		this.type = key.isPrivate() ? 'private ' : 'public ';
		this.can_encrypt = !!key.getEncryptionKey();
		this.can_sign = !!key.getSigningKey();
		this.emails = key.users.map(user => IDN.toASCII(user.userID.email)).filter(email => email);
		this.armor = armor;
		this.askDelete = ko.observable(false);
		this.openForDeletion = ko.observable(null).askDeleteHelper();
//		key.getUserIDs()
//		key.getPrimaryUser()
	}

/*
	get id() { return this.key.getKeyID().toHex().toUpperCase(); }
	get fingerprint() { return this.key.getFingerprint(); }
	get can_encrypt() { return !!this.key.getEncryptionKey(); }
	get can_sign() { return !!this.key.getSigningKey(); }
	get emails() { return this.key.users.map(user => IDN.toASCII(user.userID.email)).filter(email => email); }
	get armor() { return this.key.armor(); }
*/
	for(email) {
		return this.emails.includes(IDN.toASCII(email));
	}

	/**
	 * To show who signed, with the user id of the given address when there is one
	 */
	name(email) {
		const ids = this.key.users.map(user => user.userID).filter(id => id);
		email = IDN.toASCII(email);
		return ((ids.find(id => id.email && email == IDN.toASCII(id.email)) || ids[0])?.userID || '')
			+ ' (' + this.id + ')';
	}

	view() {
		showScreenPopup(OpenPgpKeyPopupView, [this]);
	}

	remove() {
		if (this.askDelete()) {
			storeDeletedKeys(deletedKeys().add(this.type + this.fingerprint));
			if (this.key.isPrivate()) {
				OpenPGPUserStore.privateKeys.remove(this);
				storeOpenPgpKeys(OpenPGPUserStore.privateKeys, privateKeysItem);
			} else {
				OpenPGPUserStore.publicKeys.remove(this);
				storeOpenPgpKeys(OpenPGPUserStore.publicKeys, publicKeysItem);
			}
		}
	}
/*
	toJSON() {
		return this.armor;
	}
*/
}

export const OpenPGPUserStore = new class {
	constructor() {
		this.publicKeys = ko.observableArray();
		this.privateKeys = ko.observableArray();
	}

	loadKeyrings() {
		if (loaded()) {
			loadOpenPgpKeys(publicKeysItem)
			.then(keys => {
				this.publicKeys(dedup(keys));
				console.log('openpgp.js public keys loaded');
			})
			.finally(() => {
				loadOpenPgpKeys(privateKeysItem)
				.then(keys => {
					this.privateKeys(dedup(keys));
					console.log('openpgp.js private keys loaded');
				})
				.finally(() => {
					/*SettingsGet('loadBackupKeys') && */this.loadBackupKeys(true);
				});
			});
		}
	}

	/**
	 * @param {boolean} skipDeleted The user did not ask for it, so do not bring back deleted keys
	 */
	loadBackupKeys(skipDeleted) {
		Remote.request('GetPGPKeys',
			(iError, oData) => !iError && oData.Result && this.importKeys(oData.Result, skipDeleted)
		);
	}

	/**
	 * @returns {boolean}
	 */
	isSupported() {
		return loaded();
	}

	importKey(armoredKey) {
		return this.importKeys([armoredKey]);
	}

	/**
	 * @returns {Promise<string>} the last error, empty when all keys are stored
	 */
	async importKeys(keys, skipDeleted) {
		let error = '';
		if (loaded()) {
			const deleted = deletedKeys();
			const privateKeys = this.privateKeys(),
				publicKeys = this.publicKeys();
			for (const armoredKey of keys) try {
				let key = await openpgp.readKey({armoredKey:armoredKey});
				if (!key.err) {
					key = new OpenPgpKeyModel(armoredKey, key);
					if (skipDeleted && deleted.has(key.type + key.fingerprint)) {
						continue;
					}
					deleted.delete(key.type + key.fingerprint);
					const keys = key.key.isPrivate() ? privateKeys : publicKeys;
					keys.find(entry => entry.fingerprint == key.fingerprint)
					|| keys.push(key);
				}
			} catch (e) {
				error = e.message;
				console.error(e);
			}
			this.privateKeys(sort(privateKeys));
			this.publicKeys(sort(publicKeys));
			try {
				storeOpenPgpKeys(privateKeys, privateKeysItem);
				storeOpenPgpKeys(publicKeys, publicKeysItem);
				storeDeletedKeys(deleted);
			} catch (e) {
				error = e.message;
			}
		}
		return error;
	}

	/**
		keyPair.privateKey
		keyPair.publicKey
		keyPair.revocationCertificate
	 */
	async storeKeyPair({ publicKey, privateKey }) {
		// The private key first, as a public key without it is of no use
		for (const [armor, keys, item] of [
			[privateKey, this.privateKeys, privateKeysItem],
			[publicKey, this.publicKeys, publicKeysItem]
		]) {
			const key = new OpenPgpKeyModel(armor, await openpgp.readKey({ armoredKey: armor }));
			storeOpenPgpKeys([...keys(), key], item);
			keys.push(key);
		}
	}

	/**
	 * Checks if verifying/encrypting a message is possible with given email addresses.
	 */
	hasPublicKeyForEmails(recipients) {
		const count = recipients.length,
			length = count ? recipients.filter(email =>
				this.publicKeys().find(key => key.for(email))
			).length : 0;
		return length && length === count;
	}

	getPrivateKeyFor(query/*, sign*/) {
		return findOpenPGPKey(this.privateKeys, query/*, sign*/);
	}

	/**
	 * https://docs.openpgpjs.org/#encrypt-and-decrypt-string-data-with-pgp-keys
	 */
	async decrypt(armoredText, sender)
	{
		const message = await openpgp.readMessage({ armoredMessage: armoredText }),
			privateKeys = this.privateKeys(),
			msgEncryptionKeyIDs = message.getEncryptionKeyIDs().map(key => key.bytes);
		// Find private key that can decrypt message
		let i = privateKeys.length, privateKey;
		while (i--) {
			if ((await privateKeys[i].key.getDecryptionKeys()).find(
				key => msgEncryptionKeyIDs.includes(key.getKeyID().bytes)
			)) {
				privateKey = privateKeys[i];
				break;
			}
		}
		if (privateKey) try {
			const decryptedKey = await decryptKey(privateKey, 'DECRYPT');
			if (decryptedKey) {
				const publicKeys = this.publicKeys.filter(key => key.for(sender));
				const result = await openpgp.decrypt({
					message,
					// Text has its own charset, so it must stay as it is
					format: 'binary',
					verificationKeys: publicKeys.map(({ key }) => key),
//					expectSigned: true,
//					signature: '', // Detached signature
					decryptionKeys: decryptedKey
				});
				if (result.signatures.length) {
					result.signed = await checkSignatures(result.signatures, publicKeys, sender);
				}
				result.data = bytesToString(result.data);
				return result;
			}
		} catch (err) {
			alert(err);
			console.error(err);
		}
	}

	/**
	 * https://docs.openpgpjs.org/#sign-and-verify-cleartext-messages
	 */
	async verify(message) {
		const signed = message.pgpSigned(), // { partId: "1", sigPartId: "2", micAlg: "pgp-sha256" }
			data = { ...signed },
			sender = message.from[0].email,
			publicKeys = this.publicKeys.filter(key => key.for(sender));
		if (signed && publicKeys.length) {
			data.folder = message.folder;
			data.uid = message.uid;
			data.tryGnuPG = 0;
			let response;
			if (data.sigPartId) {
				response = await Remote.post('PgpVerifyMessage', null, data);
			} else if (data.bodyPart) {
				// MimePart, signed with CRLF line endings (RFC 3156 section 5)
				response = { Result: { text: data.bodyPart.raw.replace(/\r?\n/g, '\r\n'), signature: data.sigPart.body } };
			} else {
				response = { Result: { text: message.plain(), signature: null } };
			}
			if (response) {
				const signature = response.Result.signature
					? await openpgp.readSignature({ armoredSignature: response.Result.signature })
					: null;
				const signedMessage = signature
					? await openpgp.createMessage(data.bodyPart
						? { binary: stringToBytes(response.Result.text) }
						: { text: response.Result.text })
					: await openpgp.readCleartextMessage({ cleartextMessage: response.Result.text });
//				(signature||signedMessage).getSigningKeyIDs();
				const result = await openpgp.verify({
					message: signedMessage,
					verificationKeys: publicKeys.map(({ key }) => key),
//					expectSigned: true, // !!detachedSignature
					signature: signature
				});
				return checkSignatures(result.signatures, publicKeys, sender);
			}
		}
	}

	/**
	 * https://docs.openpgpjs.org/global.html#sign
	 */
	async sign(text, privateKey, detached) {
		const signingKey = await decryptKey(privateKey);
		if (signingKey) {
			const message = detached
				? await openpgp.createMessage({ text: text })
				: await openpgp.createCleartextMessage({ text: text });
			return await openpgp.sign({
				message: message,
				signingKeys: signingKey,
				detached: !!detached
			});
		}
		throw 'Sign cancelled';
	}

	/**
	 * RFC 3156: the name of the hash that the signature really uses
	 */
	async micalg(armoredSignature) {
		const { packets } = await openpgp.readSignature({ armoredSignature });
		return 'pgp-' + openpgp.enums.read(openpgp.enums.hash, packets[0].hashAlgorithm);
	}

	/**
	 * https://docs.openpgpjs.org/global.html#encrypt
	 */
	async encrypt(text, recipients, signPrivateKey) {
		const count = recipients.length;
		recipients = recipients.map(email => this.publicKeys().find(key => key.for(email))).filter(key => key);
		if (count === recipients.length) {
			if (signPrivateKey) {
				signPrivateKey = await decryptKey(signPrivateKey);
				if (!signPrivateKey) {
					return;
				}
			}
			return await openpgp.encrypt({
				message: await openpgp.createMessage({ text: text }),
				encryptionKeys: recipients.map(pkey => pkey.key),
				signingKeys: signPrivateKey
//				signature
			});
		}
		throw 'Encrypt failed';
	}

};
