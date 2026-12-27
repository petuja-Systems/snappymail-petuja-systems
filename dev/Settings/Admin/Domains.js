import ko from 'ko';

import { Notifications } from 'Common/Enums';
import { getErrorMessage, getNotification } from 'Common/Translator';
import { showScreenPopup } from 'Knoin/Knoin';

import { DomainAdminStore } from 'Stores/Admin/Domain';
import Remote from 'Remote/Admin/Fetch';

import { DomainPopupView } from 'View/Popup/Domain';
import { DomainAliasPopupView } from 'View/Popup/DomainAlias';

export class AdminSettingsDomains /*extends AbstractViewSettings*/ {
	constructor() {
		this.domains = DomainAdminStore;
		this.username = ko.observable('');
		this.domainForDeletion = ko.observable(null).askDeleteHelper();
	}

	testUsername() {
		Remote.request('AdminDomainMatch',
			(iError, oData) => {
				const match = oData?.Result;
				if (iError) {
					alert(getErrorMessage(iError, oData));
				} else if (match.domain) {
					alert(`${match.email} matched domain: ${match.domain}`
						+ (match.whitelist ? '' : '\n' + getNotification(Notifications.AccountNotAllowed)));
				} else {
					alert(getNotification(Notifications.DomainNotAllowed));
				}
			},
			{
				username: this.username
			}
		);
	}

	createDomain() {
		showScreenPopup(DomainPopupView);
	}

	createDomainAlias() {
		showScreenPopup(DomainAliasPopupView);
	}

	deleteDomain(domain) {
		DomainAdminStore.remove(domain);
		Remote.request('AdminDomainDelete', DomainAdminStore.fetch, {
			name: domain.name
		});
	}

	disableDomain(domain) {
		domain.disabled(!domain.disabled());
		Remote.request('AdminDomainDisable', DomainAdminStore.fetch, {
			name: domain.name,
			disabled: domain.disabled() ? 1 : 0
		});
	}

	onBuild(oDom) {
		oDom.addEventListener('click', event => {
			let el = event.target.closestWithin('.b-admin-domains-list-table .e-action', oDom);
			el && ko.dataFor(el) && Remote.request('AdminDomainLoad',
				(iError, oData) => iError || showScreenPopup(DomainPopupView, [oData.Result]),
				{
					name: ko.dataFor(el).name
				}
			);

		});

		DomainAdminStore.fetch();
	}
}
