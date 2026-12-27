import { koArrayWithDestroy, koComputable } from 'External/ko';
import { isArray } from 'Common/Utils';

export const IdentityUserStore = koArrayWithDestroy();

IdentityUserStore.loading = ko.observable(false).extend({ debounce: 100 });

/** Returns the identity with one of these addresses */
IdentityUserStore.findByEmails = addresses => {
	addresses = addresses.map(item => item.email.toLowerCase());
	return IdentityUserStore.find(item => addresses.includes(item.email().toLowerCase()));
};

/** Returns main (login) identity */
IdentityUserStore.main = koComputable(() => {
	const list = IdentityUserStore();
	return isArray(list) ? list.find(item => item && !item.id()) : null;
});
