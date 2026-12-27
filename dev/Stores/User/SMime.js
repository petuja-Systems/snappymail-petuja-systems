import { addObservablesTo, koArrayWithDestroy } from 'External/ko';
import { baseCollator } from 'Common/Translator';
import Remote from 'Remote/User/Fetch';

export const SMimeUserStore = koArrayWithDestroy();

addObservablesTo(SMimeUserStore, {
	loading: false
});

/**
 * All certificates that can be used to encrypt for this address.
 * An expired one is still better than none, but only when there is no other.
 */
SMimeUserStore.encryptFor = email => {
	email = email.toLowerCase();
	const found = SMimeUserStore.filter(({ smimeencrypt, emails, emailAddress }) =>
			smimeencrypt && (emails || [emailAddress]).some(address => email === address?.toLowerCase())
		),
		valid = found.filter(({ validTo_time_t }) => validTo_time_t * 1000 > Date.now());
	return valid.length ? valid : found;
};

SMimeUserStore.loadCertificates = () => {
	SMimeUserStore([]);
	SMimeUserStore.loading(true);
	Remote.request('SMimeGetCertificates', (iError, oData) => {
		SMimeUserStore.loading(false);
		const collator = baseCollator();
		iError || SMimeUserStore(oData.Result.sort(
			(a, b) => collator.compare(a.emailAddress, b.emailAddress) || (b.validTo_time_t - a.validTo_time_t)
		));
	});
};
