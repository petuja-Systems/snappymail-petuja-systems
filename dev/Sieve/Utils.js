export const
	// import { i18n } from 'Common/Translator';
	i18n = rl.i18n,

	// import { AbstractViewPopup } from 'Knoin/AbstractViews';
	AbstractViewPopup = rl.AbstractViewPopup,

	// import { forEachObjectValue, forEachObjectEntry } from 'Common/Utils';
	forEachObjectValue = (obj, fn) => Object.values(obj).forEach(fn),
	forEachObjectEntry = (obj, fn) => Object.entries(obj).forEach(([key, value]) => fn(key, value)),

	// import { koArrayWithDestroy } from 'External/ko';
	// With this we don't need delegateRunOnDestroy
	koArrayWithDestroy = data => {
		data = ko.observableArray(data);
		data.subscribe(changes =>
			changes.forEach(item =>
				'deleted' === item.status && null == item.moved && item.value.onDestroy?.()
			)
		, data, 'arrayChange');
		return data;
	},

	// import { koComputable } from 'External/ko';
	koComputable = fn => ko.computed(fn, {'pure':true}),

	// Comma separated values, without the empty ones that would match everything
	splitList = value => value.split(',').map(item => item.trim()).filter(item => item.length),

	arrayToString = (arr, separator) =>
		(arr || []).map(item => item.toString?.() || item).join(separator),
	// import { getErrorMessage } from 'Common/Translator';
	getErrorMessage = rl.getErrorMessage,

	Remote = rl.app.Remote,

	// capabilities
	capa = ko.observableArray(),

	// Sieve scripts SieveScriptModel
	scripts = koArrayWithDestroy(),

	loading = ko.observable(false),
	serverError = ko.observable(false),
	serverErrorDesc = ko.observable(''),
	setError = text => {
		serverError(true);
		serverErrorDesc(text);
	},

	getComparators = (validOnly = 0) => {
		let result = [
			// Default
			'i;ascii-casemap',
		];
		if (capa.includes('relational') || !validOnly) {
			result.push('i;octet');
		}
		if (capa.includes('comparator-i;ascii-numeric') || !validOnly) {
			result.push('i;ascii-numeric');
		}
		if (capa.includes('comparator-i;unicode-casemap') || !validOnly) {
			result.push('i;unicode-casemap');
		}
		return result;
	},

	getMatchTypes = (validOnly = 1) => {
		let result = [':is',':contains',':matches'];
		// https://datatracker.ietf.org/doc/html/rfc6134#section-2.3
		// Only available for tests with a key_list property
		if (capa.includes('extlists') || !validOnly) {
			result.push(':list');
		}
		if (capa.includes('relational') || !validOnly) {
			result.push(':value');
			result.push(':count');
		}
		return result;
	};
