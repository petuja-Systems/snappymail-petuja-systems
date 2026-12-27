import { addObservablesTo, addComputablesTo } from 'External/ko';
import { i18n, translateTrigger } from 'Common/Translator';
import { pString } from 'Common/Utils';

import { MessagelistUserStore } from 'Stores/User/Messagelist';

import { AbstractViewPopup } from 'Knoin/AbstractViews';
import { FolderUserStore, isAllowedKeyword } from 'Stores/User/Folder';

const
	daysAgo = days => {
		const date = new Date();
		date.setDate(date.getDate() - days);
		return date.toISOString().split('T')[0];
	},

	// The option that is nearest to the date in the search
	dateValue = (params, options) => {
		const date = Date.parse(params.get('since') || params.get('before')),
			days = (Date.parse(daysAgo(0)) - date) / 86400000 * (params.get('since') ? 1 : -1),
			distance = item => Math.abs(item.id - days);
		return days ? options.filter(item => item.id * days > 0)
			.reduce((best, item) => distance(item) < distance(best) ? item : best).id : 0;
	};

export class AdvancedSearchPopupView extends AbstractViewPopup {
	constructor() {
		super('AdvancedSearch');

		addObservablesTo(this, {
			from: '',
			to: '',
			subject: '',
			text: '',
			keyword: '',
			repliedValue: -1,
			selectedDateValue: 0,
			selectedTreeValue: '',

			hasAttachment: false,
			starred: false,
			unseen: false
		});

		addComputablesTo(this, {
			showMultisearch: () => FolderUserStore.hasCapability('MULTISEARCH'),

			// Almost the same as MessageModel.tagOptions
			keywords: () => {
				const keywords = [{value:'',label:''}];
				FolderUserStore.currentFolder().optionalTags().forEach(value => {
					let lower = value.toLowerCase();
					keywords.push({
						value: value,
						label: i18n('MESSAGE_TAGS/'+lower, 0, lower)
					});
				});
				return keywords
			},

			showKeywords: () => FolderUserStore.currentFolder().permanentFlags().some(isAllowedKeyword),

			repliedOptions: () => {
				translateTrigger();
				return [
					{ id: -1, name: '' },
					{ id: 1, name: i18n('GLOBAL/YES') },
					{ id: 0, name: i18n('GLOBAL/NO') }
				];
			},

			selectedDates: () => {
				translateTrigger();
				// We should think about migrating all SEARCH/DATE_ to either SEARCH/SINCE_DATE or SEARCH/BEFORE_DATE
				// and adjust the prefix accordingly
				// let prefix_since = 'SEARCH/SINCE_DATE_';
				let prefix = 'SEARCH/SINCE_';
				let prefix_before = 'SEARCH/BEFORE_';
				return [
					{ id: 0, name: i18n('SEARCH/DATE_ALL') },
					{ id: 3, name: i18n(prefix + '3_DAYS') },
					{ id: 7, name: i18n(prefix + '7_DAYS') },
					{ id: 30, name: i18n(prefix + 'MONTH') },
					{ id: 90, name: i18n(prefix + '3_MONTHS') },
					{ id: 180, name: i18n(prefix + '6_MONTHS') },
					{ id: 365, name: i18n(prefix + 'YEAR') },
					{ id: -3, name: i18n(prefix_before + '3_DAYS') },
					{ id: -7, name: i18n(prefix_before + '7_DAYS') },
					{ id: -30, name: i18n(prefix_before + 'MONTH') },
					{ id: -90, name: i18n(prefix_before + '3_MONTHS') },
					{ id: -180, name: i18n(prefix_before + '6_MONTHS') },
					{ id: -365, name: i18n(prefix_before + 'YEAR') }
				];
			},

			selectedTree: () => {
				translateTrigger();
				let prefix = 'SEARCH/SUBFOLDERS_';
				return [
					{ id: '', name: i18n(prefix + 'NONE') },
					{ id: 'subtree-one', name: i18n(prefix + 'SUBTREE_ONE') },
					{ id: 'subtree', name: i18n(prefix + 'SUBTREE') }
				];
			}
		});
	}

	submitForm() {
		const search = this.buildSearchString();
		if (search || MessagelistUserStore.mainSearch()) {
			MessagelistUserStore.mainSearch(search);
		}

		this.close();
	}

	buildSearchString() {
		const
			self = this,
			data = [],
			// Only what separates the values is encoded, the text stays readable
			append = (key, value) => value.length && data.push(key + '=' + value.replace(/[%&+=#]/g, encodeURIComponent));

		append('from', self.from().trim());
		append('to', self.to().trim());
		append('subject', self.subject().trim());
		append('text', self.text().trim());
		append('keyword', self.keyword());
		append('in', self.selectedTreeValue());
		if (0 < self.selectedDateValue()) {
			append('since', daysAgo(self.selectedDateValue()));
		}
		else if (-1 > self.selectedDateValue()) {
			append('before', daysAgo(-self.selectedDateValue()));
		}

		// With a value, because a single word like "flagged" is a text to search for
		self.hasAttachment() && append('attachment', '1');
		self.starred() && append('flagged', '1');
		1 == self.repliedValue() && append('answered', '1');
		0 == self.repliedValue() && append('unanswered', '1');
		// The unread filter of the message list
		self.unseen() && data.push('unseen');

		return data.join('&');
	}

	onShow(search) {
		const self = this,
			params = new URLSearchParams('?'+search);
		self.from(pString(params.get('from')));
		self.to(pString(params.get('to')));
		self.subject(pString(params.get('subject')));
		self.text(pString(params.get('text')));
		self.keyword(pString(params.get('keyword')));
		self.selectedTreeValue(pString(params.get('in')));
		self.selectedDateValue(dateValue(params, self.selectedDates()));
		self.hasAttachment(params.has('attachment'));
		self.starred(params.has('flagged'));
		self.unseen(params.has('unseen'));
		if (params.has('answered')) {
			self.repliedValue(1);
		} else if (params.has('unanswered')) {
			self.repliedValue(0);
		} else {
			self.repliedValue(-1);
		}
	}
}
