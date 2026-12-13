/**
 * @file plugins/generic/paymentStatus/assets/js/paymentStatus.js
 *
 * Copyright (c) 2026
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * Payment Status backend dashboard component, modelled after Reviewer Directory:
 * server-side filtered/sorted/paginated table, URL query state sync, analytics tab,
 * manager reconciliation actions, proof storage/review, waiver requests, and receipts.
 */
(function () {
	'use strict';

	if (!window.pkp || !pkp.registry || !pkp.modules || !pkp.modules.vue) {
		return;
	}

	var vue = pkp.modules.vue;

	function format(text, params) {
		return String(text || '').replace(/\{\$(\w+)\}/g, function (match, key) {
			return Object.prototype.hasOwnProperty.call(params || {}, key) ? params[key] : match;
		});
	}

	function toSearch(params) {
		var search = new URLSearchParams();
		Object.keys(params || {}).forEach(function (key) {
			var v = params[key];
			if (v !== undefined && v !== null && v !== '' && v !== 0 && v !== '0' && v !== false) {
				search.append(key, v === true ? '1' : String(v));
			}
		});
		return search.toString();
	}

	function fromSearch(search) {
		var params = {};
		new URLSearchParams(search).forEach(function (value, key) {
			params[key] = value;
		});
		return params;
	}

	function getJson(url, params) {
		var qs = toSearch(params);
		return fetch(url + (url.indexOf('?') === -1 ? '?' : '&') + qs, {
			credentials: 'same-origin',
			headers: {'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json'}
		}).then(function (response) {
			if (!response.ok) {
				throw new Error(String(response.status));
			}
			return response.json();
		}).then(function (json) {
			if (!json || !json.status || !json.content) {
				throw new Error('content');
			}
			return json.content;
		});
	}

	function postForm(url, data) {
		var body = new URLSearchParams();
		Object.keys(data || {}).forEach(function (key) {
			if (data[key] !== undefined && data[key] !== null) {
				body.append(key, String(data[key]));
			}
		});
		return fetch(url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'X-Requested-With': 'XMLHttpRequest',
				Accept: 'application/json',
				'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
			},
			body: body.toString()
		}).then(function (response) {
			if (!response.ok) {
				throw new Error(String(response.status));
			}
			return response.json();
		});
	}

	pkp.registry.registerComponent('PaymentStatusPage', {
		name: 'PaymentStatusPage',
		props: {
			config: {type: Object, required: true}
		},
		setup: function (props) {
			var c = props.config;
			var t = c.i18n || {};
			var ms = c.methodSettings || {};
			var initialQuery = fromSearch(window.location.search);

			var scope = vue.ref((initialQuery.scope === 'journal' && c.canViewJournalScope) ? 'journal' : (initialQuery.scope === 'mine' ? 'mine' : (c.scope || 'mine')));
			var canShowAnalytics = vue.computed(function () {
				return !!(c.canManagePayments && scope.value === 'journal');
			});

			var validTabs = canShowAnalytics.value ? ['records', 'analytics', 'guidelines'] : ['records', 'guidelines'];
			var tab = vue.ref(validTabs.indexOf(initialQuery.tab) !== -1 ? initialQuery.tab : 'records');

			var dataset = vue.ref(c.initialData || {
				rows: [],
				pendingRows: [],
				total: 0,
				page: 1,
				lastPage: 1,
				stats: {currency: 'USD', total_amount_paid: '0.00', paid_totals_by_currency: [], total_overdue: 0},
				analytics: {byFeeType: [], byMethod: [], byMonth: [], pendingAmountByCurrency: []},
				facets: {methods: [], currencies: []},
				generatedAt: ''
			});
			var loading = vue.ref(false);
			var loadFailed = vue.ref(false);
			var actionNotice = vue.ref('');
			var actionError = vue.ref('');

			var statusFilter = vue.ref(typeof initialQuery.status === 'string' ? initialQuery.status : '');
			var feeTypeFilter = vue.ref(parseInt(initialQuery.feeType, 10) || 0);
			var paymentMethodFilter = vue.ref(typeof initialQuery.paymentMethod === 'string' ? initialQuery.paymentMethod : '');
			var currencyFilter = vue.ref(typeof initialQuery.currency === 'string' ? initialQuery.currency : '');
			var dateFrom = vue.ref(typeof initialQuery.dateFrom === 'string' ? initialQuery.dateFrom : '');
			var dateTo = vue.ref(typeof initialQuery.dateTo === 'string' ? initialQuery.dateTo : '');
			var overdueOnly = vue.ref(initialQuery.overdueOnly === '1');
			var searchPhrase = vue.ref(typeof initialQuery.searchPhrase === 'string' ? initialQuery.searchPhrase : '');
			var orderBy = vue.ref(typeof initialQuery.orderBy === 'string' ? initialQuery.orderBy : 'submission_id');
			var orderDirection = vue.ref(initialQuery.orderDirection === 'ASC' ? 'ASC' : 'DESC');
			var page = vue.ref(Math.max(1, parseInt(initialQuery.page, 10) || 1));

			var showFilters = vue.ref(!!(feeTypeFilter.value || paymentMethodFilter.value || currencyFilter.value || dateFrom.value || dateTo.value || overdueOnly.value));
			var showExport = vue.ref(false);
			var exportFormat = vue.ref(c.exportFormats && c.exportFormats[0] ? c.exportFormats[0].value : 'csv');

			// Payment method cards & copy helpers
			var copiedKey = vue.ref('');
			var copiedTimer = null;
			function copyText(value, key) {
				var text = String(value || '');
				if (!text) {
					return;
				}
				var markCopied = function () {
					copiedKey.value = key;
					if (copiedTimer) {
						window.clearTimeout(copiedTimer);
					}
					copiedTimer = window.setTimeout(function () {
						copiedKey.value = '';
					}, 1800);
				};
				if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
					navigator.clipboard.writeText(text).then(markCopied).catch(function () {
						fallbackCopy(text, markCopied);
					});
				} else {
					fallbackCopy(text, markCopied);
				}
			}

			function fallbackCopy(text, onDone) {
				try {
					var ta = document.createElement('textarea');
					ta.value = text;
					ta.setAttribute('readonly', 'readonly');
					ta.style.position = 'fixed';
					ta.style.opacity = '0';
					document.body.appendChild(ta);
					ta.select();
					document.execCommand('copy');
					document.body.removeChild(ta);
					onDone();
				} catch (e) {
					// Ignore if browser blocks clipboard access
				}
			}

			var paymentMethods = vue.ref(Array.isArray(c.paymentMethods) ? c.paymentMethods : []);
			var hasAnyMethod = vue.computed(function () {
				return paymentMethods.value.length > 0;
			});
			var paypalImgFailed = vue.ref(false);
			var billingContact = c.billingContact || {name: '', email: ''};

			function isPayPalMethod(method) {
				if (!method || !method.actionUrl) {
					return false;
				}
				return String(method.actionUrl).toLowerCase().indexOf('paypal') !== -1
					|| String(method.badge || '').toLowerCase().indexOf('paypal') !== -1;
			}

			function copyAllMethodDetails(method) {
				var fields = Array.isArray(method && method.fields) ? method.fields : [];
				var lines = fields.map(function (row) {
					return row.label + ': ' + row.value;
				});
				if (method && method.actionUrl) {
					lines.push(method.actionUrl);
				}
				if (lines.length) {
					copyText(lines.join('\n'), 'all-' + (method.id || 'method'));
				}
			}

			var showMethodModal = vue.ref(false);
			var methodSaving = vue.ref(false);
			var methodFormError = vue.ref('');
			var methodForm = vue.ref({
				id: '',
				type: 'bank',
				title: '',
				badge: '',
				subtitle: '',
				actionUrl: '',
				actionLabel: '',
				fields: []
			});

			function openMethodModal(method) {
				methodFormError.value = '';
				if (method) {
					methodForm.value = {
						id: method.id || '',
						type: method.type || 'custom',
						title: method.title || '',
						badge: method.badge || '',
						subtitle: method.subtitle || '',
						actionUrl: method.actionUrl || '',
						actionLabel: method.actionLabel || '',
						fields: Array.isArray(method.fields)
							? method.fields.map(function (f) {
								return {
									label: f.label || '',
									value: f.value || '',
									copyable: !!f.copyable,
									mono: !!f.mono
								};
							})
							: []
					};
				} else {
					methodForm.value = {
						id: '',
						type: 'custom',
						title: '',
						badge: '',
						subtitle: '',
						actionUrl: '',
						actionLabel: '',
						fields: [{label: '', value: '', copyable: true, mono: false}]
					};
				}
				showMethodModal.value = true;
			}

			function closeMethodModal() {
				if (methodSaving.value) {
					return;
				}
				showMethodModal.value = false;
				methodFormError.value = '';
			}

			function addMethodField() {
				methodForm.value.fields.push({label: '', value: '', copyable: true, mono: false});
			}

			function removeMethodField(idx) {
				methodForm.value.fields.splice(idx, 1);
			}

			function saveMethodAction() {
				methodFormError.value = '';
				var title = String(methodForm.value.title || '').trim();
				if (!title) {
					methodFormError.value = t['methods.titleRequired'];
					return;
				}
				var cleanedFields = (methodForm.value.fields || []).filter(function (f) {
					return String(f.label || '').trim() !== '' && String(f.value || '').trim() !== '';
				});
				methodSaving.value = true;
				actionNotice.value = '';
				actionError.value = '';
				postForm(c.savePaymentMethodUrl, {
					csrfToken: c.csrfToken,
					id: methodForm.value.id || '',
					type: methodForm.value.type || 'custom',
					title: title,
					badge: methodForm.value.badge || '',
					subtitle: methodForm.value.subtitle || '',
					actionUrl: methodForm.value.actionUrl || '',
					actionLabel: methodForm.value.actionLabel || '',
					fieldsJson: JSON.stringify(cleanedFields)
				}).then(function (json) {
					if (!json || !json.status) {
						methodFormError.value = (json && json.content) ? String(json.content) : t.loadError;
						return;
					}
					if (json.content && Array.isArray(json.content.paymentMethods)) {
						paymentMethods.value = json.content.paymentMethods;
					}
					actionNotice.value = (json.content && json.content.message) ? String(json.content.message) : '';
					showMethodModal.value = false;
				}).catch(function () {
					methodFormError.value = t.loadError;
				}).finally(function () {
					methodSaving.value = false;
				});
			}

			function deleteMethodAction(method) {
				if (!method || !method.id) {
					return;
				}
				if (!window.confirm(format(t['methods.deleteConfirm'], {title: method.title || ''}))) {
					return;
				}
				actionNotice.value = '';
				actionError.value = '';
				postForm(c.deletePaymentMethodUrl, {
					csrfToken: c.csrfToken,
					id: method.id
				}).then(function (json) {
					if (!json || !json.status) {
						actionError.value = (json && json.content) ? String(json.content) : t.loadError;
						return;
					}
					if (json.content && Array.isArray(json.content.paymentMethods)) {
						paymentMethods.value = json.content.paymentMethods;
					}
					actionNotice.value = (json.content && json.content.message) ? String(json.content.message) : '';
				}).catch(function () {
					actionError.value = t.loadError;
				});
			}

			function goToProofUpload() {
				setTab('records');
				vue.nextTick(function () {
					var el = document.getElementById('ps-dir-proof');
					if (el && el.scrollIntoView) {
						el.scrollIntoView({behavior: 'smooth', block: 'start'});
					}
				});
			}

			var statuses = [
				{id: 'PENDING', label: t.pending},
				{id: 'PAID', label: t.paid},
				{id: 'WAIVED', label: t.waived}
			];

			var statusLabels = {
				PENDING: t.pendingPayment || t.pending,
				PAID: t.paid,
				WAIVED: t.waived
			};

			var columns = vue.computed(function () {
				return [
					{id: 'submission_id', label: t.submission, sort: 'submission_id'},
					{id: 'fee_type', label: t.feeType, sort: 'fee_type'},
					{id: 'amount', label: t.amount, sort: 'amount'},
					{id: 'status', label: t.status, sort: 'status'},
					{id: 'date', label: t.date, sort: 'date'},
					{id: 'action', label: t.action, sort: null}
				];
			});

			var stats = vue.computed(function () {
				return dataset.value.stats || {currency: 'USD', total_amount_paid: '0.00', paid_totals_by_currency: [], total_overdue: 0};
			});

			var analytics = vue.computed(function () {
				return dataset.value.analytics || {byFeeType: [], byMethod: [], byMonth: [], pendingAmountByCurrency: []};
			});

			var facets = vue.computed(function () {
				return dataset.value.facets || {methods: [], currencies: []};
			});

			var extraCurrencyTotals = vue.computed(function () {
				var list = Array.isArray(stats.value.paid_totals_by_currency) ? stats.value.paid_totals_by_currency : [];
				if (list.length <= 1) {
					return '';
				}
				return list.map(function (item) {
					return item.currency + ' ' + item.amount;
				}).join(' · ');
			});

			var summary = vue.computed(function () {
				var s = stats.value;
				var counts = {
					PENDING: Number(s.total_pending || 0),
					PAID: Number(s.total_paid || 0),
					WAIVED: Number(s.total_waived || 0)
				};
				var total = counts.PENDING + counts.PAID + counts.WAIVED;
				return {
					total: total,
					items: statuses.map(function (item) {
						var count = counts[item.id] || 0;
						return {
							id: item.id,
							label: item.label,
							count: count,
							percent: total ? Math.round(count * 1000 / total) / 10 : 0,
							isActive: statusFilter.value === item.id
						};
					})
				};
			});

			var sortDescriptor = vue.computed(function () {
				return {
					column: orderBy.value,
					direction: orderDirection.value === 'ASC' ? 'ascending' : 'descending'
				};
			});

			var activeFeeTypeLabel = vue.computed(function () {
				var ft = Number(feeTypeFilter.value || 0);
				if (!ft || !Array.isArray(c.feeTypes)) {
					return '';
				}
				var match = c.feeTypes.find(function (item) { return Number(item.id) === ft; });
				return match ? match.label : '';
			});

			var hasActiveFilters = vue.computed(function () {
				return !!(statusFilter.value || feeTypeFilter.value || paymentMethodFilter.value || currencyFilter.value || dateFrom.value || dateTo.value || overdueOnly.value || searchPhrase.value);
			});

			function currentRequestParams() {
				return {
					scope: scope.value,
					status: statusFilter.value,
					feeType: feeTypeFilter.value,
					paymentMethod: paymentMethodFilter.value,
					currency: currencyFilter.value,
					dateFrom: dateFrom.value,
					dateTo: dateTo.value,
					overdueOnly: overdueOnly.value,
					searchPhrase: searchPhrase.value,
					orderBy: orderBy.value,
					orderDirection: orderDirection.value,
					page: page.value
				};
			}

			function updateAddress() {
				var params = {};
				if (tab.value !== 'records') {
					params.tab = tab.value;
				}
				if (c.canViewJournalScope) {
					params.scope = scope.value;
				}
				if (statusFilter.value) {
					params.status = statusFilter.value;
				}
				if (feeTypeFilter.value) {
					params.feeType = feeTypeFilter.value;
				}
				if (paymentMethodFilter.value) {
					params.paymentMethod = paymentMethodFilter.value;
				}
				if (currencyFilter.value) {
					params.currency = currencyFilter.value;
				}
				if (dateFrom.value) {
					params.dateFrom = dateFrom.value;
				}
				if (dateTo.value) {
					params.dateTo = dateTo.value;
				}
				if (overdueOnly.value) {
					params.overdueOnly = '1';
				}
				if (searchPhrase.value) {
					params.searchPhrase = searchPhrase.value;
				}
				if (orderBy.value !== 'submission_id' || orderDirection.value !== 'DESC') {
					params.orderBy = orderBy.value;
					params.orderDirection = orderDirection.value;
				}
				if (page.value > 1) {
					params.page = page.value;
				}
				var qs = toSearch(params);
				window.history.replaceState(window.history.state, '', window.location.pathname + (qs ? '?' + qs : '') + window.location.hash);
			}

			var requestSeq = 0;
			function loadData() {
				var seq = ++requestSeq;
				loading.value = true;
				loadFailed.value = false;
				updateAddress();
				return getJson(c.dataUrl, currentRequestParams()).then(function (content) {
					if (seq !== requestSeq) {
						return;
					}
					dataset.value = content;
					page.value = content.page || 1;
				}).catch(function () {
					if (seq === requestSeq) {
						loadFailed.value = true;
					}
				}).finally(function () {
					if (seq === requestSeq) {
						loading.value = false;
					}
				});
			}

			function setTab(nextTab) {
				if (nextTab === 'analytics' && !canShowAnalytics.value) {
					nextTab = 'records';
				}
				tab.value = nextTab;
				showExport.value = false;
				updateAddress();
			}

			function switchScope(nextScope) {
				if (scope.value === nextScope) {
					return;
				}
				scope.value = nextScope;
				if (nextScope !== 'journal' && tab.value === 'analytics') {
					tab.value = 'records';
				}
				page.value = 1;
				loadData();
			}

			function selectStatus(id) {
				overdueOnly.value = false;
				statusFilter.value = statusFilter.value === id ? '' : id;
				page.value = 1;
				loadData();
			}

			function toggleOverdueTile() {
				if (overdueOnly.value && statusFilter.value === 'PENDING') {
					overdueOnly.value = false;
					statusFilter.value = '';
				} else {
					statusFilter.value = 'PENDING';
					overdueOnly.value = true;
				}
				page.value = 1;
				loadData();
			}

			function applyFilters() {
				page.value = 1;
				loadData();
			}

			function clearFilters() {
				statusFilter.value = '';
				feeTypeFilter.value = 0;
				paymentMethodFilter.value = '';
				currencyFilter.value = '';
				dateFrom.value = '';
				dateTo.value = '';
				overdueOnly.value = false;
				searchPhrase.value = '';
				page.value = 1;
				loadData();
			}

			function onSearch(phrase) {
				searchPhrase.value = phrase || '';
				page.value = 1;
				loadData();
			}

			function onSort(columnId) {
				var column = columns.value.find(function (item) { return item.id === columnId; });
				if (!column || !column.sort) {
					return;
				}
				if (orderBy.value === column.sort) {
					orderDirection.value = orderDirection.value === 'ASC' ? 'DESC' : 'ASC';
				} else {
					orderBy.value = column.sort;
					orderDirection.value = (column.sort === 'submission_id' || column.sort === 'amount' || column.sort === 'date') ? 'DESC' : 'ASC';
				}
				page.value = 1;
				loadData();
			}

			function setPage(number) {
				page.value = number;
				loadData();
				var table = document.getElementById('ps-dir-table');
				if (table && table.scrollIntoView) {
					table.scrollIntoView({block: 'start'});
				}
			}

			function downloadExport() {
				showExport.value = false;
				var params = currentRequestParams();
				params.format = exportFormat.value;
				window.location.href = c.exportUrl + (c.exportUrl.indexOf('?') === -1 ? '?' : '&') + toSearch(params);
			}

			function receiptHref(row) {
				return c.receiptUrl + (c.receiptUrl.indexOf('?') === -1 ? '?' : '&') + toSearch({
					submissionId: row.submission_id,
					feeType: row.fee_type_id
				});
			}

			function proofDownloadHref(proofId) {
				return c.downloadProofUrl + (c.downloadProofUrl.indexOf('?') === -1 ? '?' : '&') + toSearch({proofId: proofId});
			}

			function runPostAction(url, payload) {
				actionNotice.value = '';
				actionError.value = '';
				payload.csrfToken = c.csrfToken;
				return postForm(url, payload).then(function (json) {
					if (!json || !json.status) {
						actionError.value = (json && json.content) ? String(json.content) : t.loadError;
						return;
					}
					actionNotice.value = (json.content && json.content.message) ? String(json.content.message) : '';
					return loadData();
				}).catch(function () {
					actionError.value = t.loadError;
				});
			}

			function confirmPaidAction(row) {
				if (!window.confirm(t['manager.confirmPaidPrompt'])) {
					return;
				}
				runPostAction(c.confirmPaymentUrl, {
					queuedPaymentId: row.queued_payment_id,
					paymentMethod: 'ManualPayment'
				});
			}

			function toggleWaiverAction(row, waive) {
				runPostAction(c.toggleWaiverUrl, {
					submissionId: row.submission_id,
					feeType: row.fee_type_id,
					waive: waive ? '1' : '0'
				});
			}

			function sendReminderAction(row) {
				runPostAction(c.sendReminderUrl, {
					submissionId: row.submission_id,
					feeType: row.fee_type_id
				});
			}

			function reviewProofAction(row, decision) {
				var note = '';
				if (decision === 'rejected') {
					var entered = window.prompt(t['manager.rejectNotePrompt'], '');
					if (entered === null) {
						return;
					}
					note = entered;
				}
				runPostAction(c.reviewProofUrl, {
					proofId: row.proof_id,
					decision: decision,
					note: note
				});
			}

			function requestWaiverAction(row) {
				var reason = window.prompt(t['waiver.reasonPrompt'], '');
				if (reason === null || !reason.trim()) {
					return;
				}
				runPostAction(c.requestWaiverUrl, {
					submissionId: row.submission_id,
					feeType: row.fee_type_id,
					reason: reason.trim()
				});
			}

			function submitParentForm(event, validate) {
				var target = event && event.currentTarget ? event.currentTarget : (event && event.target ? event.target : null);
				var form = target ? target.closest('form') : null;
				if (!form) {
					return;
				}
				if (validate && typeof form.reportValidity === 'function' && !form.reportValidity()) {
					return;
				}
				form.submit();
			}

			function submitPayPost(row) {
				var form = document.createElement('form');
				form.method = 'POST';
				form.action = c.payUrl;
				form.style.display = 'none';
				var fields = {
					csrfToken: c.csrfToken,
					submissionId: row.submission_id,
					feeType: row.fee_type_id
				};
				Object.keys(fields).forEach(function (name) {
					var input = document.createElement('input');
					input.type = 'hidden';
					input.name = name;
					input.value = String(fields[name]);
					form.appendChild(input);
				});
				document.body.appendChild(form);
				form.submit();
			}

			function rowActions(row) {
				var actions = [];
				if (row.status === 'PENDING') {
					if (c.canManagePayments && scope.value === 'journal') {
						actions.push({label: t.payNow, name: 'payNow'});
						actions.push({label: t['manager.waiveFee'], name: 'waiveFee'});
						actions.push({label: t['manager.sendReminder'], name: 'sendReminder'});
						if (row.proof_id) {
							actions.push({label: t['proof.viewFile'], name: 'viewProof'});
							if (row.proof_status === 'pending_review') {
								actions.push({label: t['proof.verify'], name: 'verifyProof'});
								actions.push({label: t['proof.reject'], name: 'rejectProof', isWarnable: true});
							}
						}
					} else {
						if (row.proof_id) {
							actions.push({label: t['proof.viewFile'], name: 'viewProof'});
						}
						if (c.enableWaiverRequests) {
							actions.push({label: t['waiver.requestButton'], name: 'requestWaiver'});
						}
					}
					actions.push({label: t['receipt.openInvoice'], name: 'openReceipt'});
				} else if (row.status === 'PAID') {
					if (row.proof_id) {
						actions.push({label: t['proof.viewFile'], name: 'viewProof'});
					}
				} else if (row.status === 'WAIVED') {
					if (c.canManagePayments && scope.value === 'journal') {
						actions.push({label: t['manager.removeWaiver'], name: 'removeWaiver', isWarnable: true});
					}
				}
				return actions;
			}

			function onRowAction(actionName, row) {
				if (!row) {
					return;
				}
				if (actionName === 'payNow') {
					submitPayPost(row);
				} else if (actionName === 'openReceipt') {
					window.open(receiptHref(row), '_blank', 'noopener');
				} else if (actionName === 'viewProof' && row.proof_id) {
					window.open(proofDownloadHref(row.proof_id), '_blank', 'noopener');
				} else if (actionName === 'waiveFee') {
					toggleWaiverAction(row, true);
				} else if (actionName === 'removeWaiver') {
					toggleWaiverAction(row, false);
				} else if (actionName === 'sendReminder') {
					sendReminderAction(row);
				} else if (actionName === 'verifyProof') {
					reviewProofAction(row, 'verified');
				} else if (actionName === 'rejectProof') {
					reviewProofAction(row, 'rejected');
				} else if (actionName === 'requestWaiver') {
					requestWaiverAction(row);
				}
			}

			// If URL query params differed from default initialData, sync once on mount.
			if (Object.keys(initialQuery).some(function (k) { return k !== 'tab' && k !== 'scope'; })) {
				loadData();
			}

			return {
				c: c,
				t: t,
				ms: ms,
				format: format,
				tab: tab,
				scope: scope,
				canShowAnalytics: canShowAnalytics,
				loading: loading,
				loadFailed: loadFailed,
				actionNotice: actionNotice,
				actionError: actionError,
				dataset: dataset,
				stats: stats,
				analytics: analytics,
				facets: facets,
				extraCurrencyTotals: extraCurrencyTotals,
				copiedKey: copiedKey,
				copyText: copyText,
				copyAllMethodDetails: copyAllMethodDetails,
				goToProofUpload: goToProofUpload,
				paymentMethods: paymentMethods,
				isPayPalMethod: isPayPalMethod,
				hasAnyMethod: hasAnyMethod,
				paypalImgFailed: paypalImgFailed,
				billingContact: billingContact,
				showMethodModal: showMethodModal,
				methodSaving: methodSaving,
				methodFormError: methodFormError,
				methodForm: methodForm,
				openMethodModal: openMethodModal,
				closeMethodModal: closeMethodModal,
				addMethodField: addMethodField,
				removeMethodField: removeMethodField,
				saveMethodAction: saveMethodAction,
				deleteMethodAction: deleteMethodAction,
				statusFilter: statusFilter,
				feeTypeFilter: feeTypeFilter,
				paymentMethodFilter: paymentMethodFilter,
				currencyFilter: currencyFilter,
				dateFrom: dateFrom,
				dateTo: dateTo,
				overdueOnly: overdueOnly,
				showFilters: showFilters,
				activeFeeTypeLabel: activeFeeTypeLabel,
				hasActiveFilters: hasActiveFilters,
				searchPhrase: searchPhrase,
				page: page,
				columns: columns,
				statuses: statuses,
				statusLabels: statusLabels,
				summary: summary,
				sortDescriptor: sortDescriptor,
				showExport: showExport,
				exportFormat: exportFormat,
				setTab: setTab,
				switchScope: switchScope,
				loadData: loadData,
				selectStatus: selectStatus,
				toggleOverdueTile: toggleOverdueTile,
				applyFilters: applyFilters,
				clearFilters: clearFilters,
				onSearch: onSearch,
				onSort: onSort,
				setPage: setPage,
				downloadExport: downloadExport,
				receiptHref: receiptHref,
				proofDownloadHref: proofDownloadHref,
				confirmPaidAction: confirmPaidAction,
				toggleWaiverAction: toggleWaiverAction,
				sendReminderAction: sendReminderAction,
				reviewProofAction: reviewProofAction,
				requestWaiverAction: requestWaiverAction,
				submitParentForm: submitParentForm,
				submitPayPost: submitPayPost,
				rowActions: rowActions,
				onRowAction: onRowAction
			};
		},
		template:
'<div class="psDir">' +
'  <div class="psDir__top">' +
'    <div class="psDir__tabs" role="tablist">' +
'      <button type="button" role="tab" class="psDir__tab" :class="{\'is-active\': tab === \'records\'}" :aria-selected="tab === \'records\' ? \'true\' : \'false\'" @click="setTab(\'records\')">{{ t.tabRecords }}</button>' +
'      <button v-if="canShowAnalytics" type="button" role="tab" class="psDir__tab" :class="{\'is-active\': tab === \'analytics\'}" :aria-selected="tab === \'analytics\' ? \'true\' : \'false\'" @click="setTab(\'analytics\')">{{ t.tabAnalytics }}</button>' +
'      <button type="button" role="tab" class="psDir__tab" :class="{\'is-active\': tab === \'guidelines\'}" :aria-selected="tab === \'guidelines\' ? \'true\' : \'false\'" @click="setTab(\'guidelines\')">{{ t.tabGuidelines }}</button>' +
'    </div>' +
'    <div class="psDir__topRight">' +
'      <div v-if="c.canViewJournalScope && tab !== \'guidelines\'" class="psDir__scopeGroup" role="group">' +
'        <button type="button" class="psDir__scopeBtn" :class="{\'is-active\': scope === \'mine\'}" @click="switchScope(\'mine\')">{{ t.scopeMine }}</button>' +
'        <button type="button" class="psDir__scopeBtn" :class="{\'is-active\': scope === \'journal\'}" @click="switchScope(\'journal\')">{{ t.scopeJournal }}</button>' +
'      </div>' +
'      <div class="psDir__topMeta">' +
'        <p class="psDir__generated" aria-live="polite">' +
'          <span v-if="dataset.generatedAt">{{ format(t.generatedAt, {date: dataset.generatedAt}) }}</span>' +
'          <PkpSpinner v-if="loading"></PkpSpinner>' +
'        </p>' +
'        <div v-if="tab === \'records\'" class="psDir__exportWrap">' +
'          <PkpButton :is-primary="true" :aria-expanded="showExport ? \'true\' : \'false\'" aria-controls="ps-dir-export" @click="showExport = !showExport">{{ t.export }}</PkpButton>' +
'          <div v-if="showExport" id="ps-dir-export" class="psDir__export" role="group" :aria-label="t.exportTitle">' +
'            <p class="psDir__exportTitle">{{ t.exportTitle }}</p>' +
'            <fieldset><legend>{{ t.exportFormat }}</legend>' +
'              <label v-for="item in c.exportFormats" :key="item.value"><input type="radio" name="psDirFormat" :value="item.value" v-model="exportFormat"> {{ item.label }}</label>' +
'            </fieldset>' +
'            <div class="psDir__buttons">' +
'              <PkpButton @click="showExport = false">{{ t.cancel }}</PkpButton>' +
'              <PkpButton :is-primary="true" @click="downloadExport">{{ t.download }}</PkpButton>' +
'            </div>' +
'          </div>' +
'        </div>' +
'      </div>' +
'    </div>' +
'  </div>' +

'  <div v-if="actionNotice" class="psDir__notice" role="status"><span>{{ actionNotice }}</span><PkpButton :is-link="true" @click="actionNotice = \'\'">×</PkpButton></div>' +
'  <div v-if="actionError" class="psDir__error" role="alert"><span>{{ actionError }}</span><PkpButton :is-link="true" @click="actionError = \'\'">×</PkpButton></div>' +
'  <div v-if="loadFailed" class="psDir__error" role="alert">{{ t.loadError }} <PkpButton @click="loadData">{{ t.retry }}</PkpButton></div>' +

// ================= Tab 1: Payment Records =================
'  <div v-show="tab === \'records\'" role="tabpanel">' +
'    <section class="psDir__panel" aria-labelledby="ps-dir-overview">' +
'      <h2 id="ps-dir-overview" class="psDir__heading">{{ t.overviewHeading }}</h2>' +
'      <p class="psDir__note">{{ t.overviewNote }}</p>' +
'      <ul class="psDir__tiles">' +
'        <li class="psDir__tile" :class="{\'is-active\': statusFilter === \'\' && !overdueOnly}">' +
'          <button type="button" class="psDir__tileButton" :aria-pressed="statusFilter === \'\' && !overdueOnly ? \'true\' : \'false\'" @click="selectStatus(\'\')">' +
'            <span class="psDir__tileCount">{{ stats.total_all || 0 }}</span>' +
'            <span class="psDir__tileName">{{ t.allRecords }}</span>' +
'          </button>' +
'        </li>' +
'        <li v-for="item in statuses" :key="item.id" class="psDir__tile" :class="[\'psDir__tile--\' + item.id, {\'is-active\': statusFilter === item.id && !overdueOnly, \'is-zero\': !summary.items.find(function(x){return x.id===item.id;}).count}]">' +
'          <button type="button" class="psDir__tileButton" :aria-pressed="statusFilter === item.id && !overdueOnly ? \'true\' : \'false\'" @click="selectStatus(item.id)">' +
'            <span class="psDir__tileCount">{{ summary.items.find(function(x){return x.id===item.id;}).count }}</span>' +
'            <span class="psDir__tileName">{{ item.label }}</span>' +
'          </button>' +
'        </li>' +
'        <li class="psDir__tile psDir__tile--OVERDUE" :class="{\'is-active\': overdueOnly, \'is-zero\': !stats.total_overdue}">' +
'          <button type="button" class="psDir__tileButton" :aria-pressed="overdueOnly ? \'true\' : \'false\'" @click="toggleOverdueTile">' +
'            <span class="psDir__tileCount">{{ stats.total_overdue || 0 }}</span>' +
'            <span class="psDir__tileName">{{ format(t.overdueLabel, {days: c.overdueDays}) }}</span>' +
'          </button>' +
'        </li>' +
'        <li class="psDir__tile psDir__tile--static psDir__tile--amount">' +
'          <div class="psDir__tileButton">' +
'            <span class="psDir__tileCount">{{ stats.currency }} {{ stats.total_amount_paid }}</span>' +
'            <span class="psDir__tileName">{{ t.totalAmountPaid }}</span>' +
'            <span v-if="extraCurrencyTotals" class="psDir__tileSub">{{ extraCurrencyTotals }}</span>' +
'          </div>' +
'        </li>' +
'      </ul>' +

'      <h3 class="psDir__subheading">{{ t.statusDistributionHeading }} <span class="psDir__muted">{{ format(t.recordsCount, {n: summary.total}) }}</span></h3>' +
'      <p class="psDir__note">{{ t.statusDistributionDescription }}</p>' +
'      <div v-if="summary.total" class="psDir__bar" aria-hidden="true">' +
'        <span v-for="item in summary.items" :key="item.id" v-show="item.count" class="psDir__barPart" :class="[\'psDir--\' + item.id, {\'is-dimmed\': statusFilter && !item.isActive}]" :style="{flexGrow: item.count}" :title="item.label + \': \' + item.count"></span>' +
'      </div>' +
'      <ul class="psDir__legend">' +
'        <li v-for="item in summary.items" :key="item.id">' +
'          <button type="button" class="psDir__legendButton" :class="{\'is-active\': item.isActive && !overdueOnly, \'is-zero\': !item.count}" :aria-pressed="item.isActive && !overdueOnly ? \'true\' : \'false\'" @click="selectStatus(item.id)">' +
'            <span class="psDir__dot" :class="\'psDir--\' + item.id" aria-hidden="true"></span>' +
'            <span>{{ item.label }}</span> <strong>{{ item.count }}</strong> <span class="psDir__muted">({{ item.percent }}%)</span>' +
'          </button>' +
'        </li>' +
'      </ul>' +
'      <PkpButton v-if="statusFilter || overdueOnly" :is-link="true" @click="selectStatus(\'\')">{{ t.clearStatusFilter }}</PkpButton>' +
'    </section>' +

'    <section class="psDir__panel">' +
'      <div class="psDir__filtersBar">' +
'        <PkpButton :aria-expanded="showFilters ? \'true\' : \'false\'" aria-controls="ps-dir-filters" @click="showFilters = !showFilters">{{ showFilters ? t.filtersHide : t.filtersShow }}</PkpButton>' +
'        <ul v-if="hasActiveFilters" class="psDir__chips" :aria-label="t.activeFilters">' +
'          <li v-if="statusFilter"><button type="button" class="psDir__chip" @click="selectStatus(\'\')">{{ t.status }}: {{ statusLabels[statusFilter] }} <span aria-hidden="true">×</span></button></li>' +
'          <li v-if="overdueOnly"><button type="button" class="psDir__chip" @click="overdueOnly = false; applyFilters()">{{ t.overdueOnly }} <span aria-hidden="true">×</span></button></li>' +
'          <li v-if="activeFeeTypeLabel"><button type="button" class="psDir__chip" @click="feeTypeFilter = 0; applyFilters()">{{ activeFeeTypeLabel }} <span aria-hidden="true">×</span></button></li>' +
'          <li v-if="paymentMethodFilter"><button type="button" class="psDir__chip" @click="paymentMethodFilter = \'\'; applyFilters()">{{ t.paymentMethod }}: {{ paymentMethodFilter }} <span aria-hidden="true">×</span></button></li>' +
'          <li v-if="currencyFilter"><button type="button" class="psDir__chip" @click="currencyFilter = \'\'; applyFilters()">{{ t.currency }}: {{ currencyFilter }} <span aria-hidden="true">×</span></button></li>' +
'          <li v-if="dateFrom"><button type="button" class="psDir__chip" @click="dateFrom = \'\'; applyFilters()">{{ t.dateFrom }}: {{ dateFrom }} <span aria-hidden="true">×</span></button></li>' +
'          <li v-if="dateTo"><button type="button" class="psDir__chip" @click="dateTo = \'\'; applyFilters()">{{ t.dateTo }}: {{ dateTo }} <span aria-hidden="true">×</span></button></li>' +
'          <li v-if="searchPhrase"><button type="button" class="psDir__chip" @click="onSearch(\'\')">{{ searchPhrase }} <span aria-hidden="true">×</span></button></li>' +
'        </ul>' +
'        <PkpButton v-if="hasActiveFilters" :is-link="true" @click="clearFilters">{{ t.filtersClear }}</PkpButton>' +
'      </div>' +
'      <div v-show="showFilters" id="ps-dir-filters" class="psDir__filters">' +
'        <div class="psDir__filterGrid">' +
'          <div class="psDir__field"><label for="ps-f-fee">{{ t.feeType }}</label><select id="ps-f-fee" v-model.number="feeTypeFilter"><option :value="0">{{ t.allFeeTypes }}</option><option v-for="ft in c.feeTypes" :key="ft.id" :value="ft.id">{{ ft.label }}</option></select></div>' +
'          <div class="psDir__field"><label for="ps-f-method">{{ t.paymentMethod }}</label><select id="ps-f-method" v-model="paymentMethodFilter"><option value="">{{ t.allMethods }}</option><option v-for="m in facets.methods" :key="m" :value="m">{{ m }}</option></select></div>' +
'          <div class="psDir__field"><label for="ps-f-curr">{{ t.currency }}</label><select id="ps-f-curr" v-model="currencyFilter"><option value="">{{ t.allCurrencies }}</option><option v-for="cur in facets.currencies" :key="cur" :value="cur">{{ cur }}</option></select></div>' +
'          <div class="psDir__field"><label for="ps-f-from">{{ t.dateFrom }}</label><input id="ps-f-from" type="date" v-model="dateFrom"></div>' +
'          <div class="psDir__field"><label for="ps-f-to">{{ t.dateTo }}</label><input id="ps-f-to" type="date" v-model="dateTo"></div>' +
'          <label class="psDir__check"><input type="checkbox" v-model="overdueOnly"> {{ t.overdueOnly }}</label>' +
'        </div>' +
'        <div class="psDir__buttons">' +
'          <PkpButton @click="clearFilters">{{ t.filtersClear }}</PkpButton>' +
'          <PkpButton :is-primary="true" @click="applyFilters">{{ t.filtersApply }}</PkpButton>' +
'        </div>' +
'      </div>' +
'    </section>' +

'    <section class="psDir__panel" id="ps-dir-table">' +
'      <div class="psDir__toolbar">' +
'        <div class="psDir__search"><PkpSearch :search-phrase="searchPhrase" :search-label="t.searchPlaceholder" @search-phrase-changed="onSearch"></PkpSearch></div>' +
'        <span class="psDir__count" aria-live="polite">{{ format(t.recordsCount, {n: dataset.total || 0}) }}</span>' +
'      </div>' +

'      <div class="psDir__tableWrap" :class="{\'is-loading\': loading}">' +
'        <PkpTable :aria-label="t.tabRecords" :sort-descriptor="sortDescriptor" @sort="onSort">' +
'          <PkpTableHeader>' +
'            <PkpTableColumn v-for="column in columns" :key="column.id" :id="column.id" :allows-sorting="!!column.sort">{{ column.label }}</PkpTableColumn>' +
'          </PkpTableHeader>' +
'          <PkpTableBody :empty-text="t.noPaymentRecordsDescription">' +
'            <PkpTableRow v-for="r in (dataset.rows || [])" :key="r.key">' +
'              <PkpTableCell :full-width-truncated="true" class="psDir__cell--submission">' +
'                <div class="psDir__submissionLine">' +
'                  <a v-if="r.workflow_url" class="psDir__idPill" :href="r.workflow_url" :title="format(t.openSubmission, {id: r.submission_id})">#{{ r.submission_id }}</a>' +
'                  <span v-else class="psDir__idPill">#{{ r.submission_id }}</span>' +
'                  <span class="psDir__titleText" :title="r.title">{{ r.title }}</span>' +
'                </div>' +
'                <div v-if="scope === \'journal\' && r.author_name" class="psDir__authorLine" :title="r.author_name">{{ r.author_name }}</div>' +
'              </PkpTableCell>' +
'              <PkpTableCell :fit-content="true"><span class="psDir__tag">{{ r.fee_type }}</span></PkpTableCell>' +
'              <PkpTableCell :fit-content="true" class="psDir__amountCell"><span class="psDir__amount">{{ r.currency }} {{ r.amount }}</span></PkpTableCell>' +
'              <PkpTableCell :fit-content="true">' +
'                <div class="psDir__statusRow">' +
'                  <span class="psDir__statusPill" :class="\'psDir__statusPill--\' + r.status">' +
'                    <span class="psDir__dot" :class="\'psDir--\' + r.status" aria-hidden="true"></span>' +
'                    {{ statusLabels[r.status] || r.status }}' +
'                  </span>' +
'                  <span v-if="r.status === \'PENDING\' && r.pending_days > 0" class="psDir__agePill" :class="{\'is-overdue\': r.is_overdue}">{{ format(t.daysPending, {days: r.pending_days}) }}</span>' +
'                </div>' +
'                <div v-if="r.payment_method || r.proof_submitted_at" class="psDir__statusMeta">' +
'                  <span v-if="r.payment_method" class="psDir__metaText">{{ r.payment_method }}</span>' +
'                  <span v-if="r.proof_submitted_at" class="psDir__proofBadge" :class="\'psDir__proofBadge--\' + (r.proof_status || \'pending_review\')">{{ t[\'proofStatus.\' + (r.proof_status || \'pending_review\')] }}</span>' +
'                </div>' +
'              </PkpTableCell>' +
'              <PkpTableCell :fit-content="true"><span class="psDir__dateText">{{ r.date_formatted }}</span></PkpTableCell>' +
'              <PkpTableCell :fit-content="true">' +
'                <div class="psDir__actions">' +
'                  <PkpButton v-if="r.status === \'PENDING\' && !(c.canManagePayments && scope === \'journal\')" :is-primary="true" size-variant="compact" @click="submitPayPost(r)">{{ t.payNow }}</PkpButton>' +
'                  <PkpButton v-else-if="r.status === \'PENDING\' && c.canManagePayments && scope === \'journal\'" :is-primary="true" size-variant="compact" @click="confirmPaidAction(r)">{{ t[\'manager.confirmPaid\'] }}</PkpButton>' +
'                  <PkpButton v-else size-variant="compact" @click="onRowAction(\'openReceipt\', r)">{{ t[\'receipt.openReceipt\'] }}</PkpButton>' +
'                  <DropdownActions v-if="rowActions(r).length" button-variant="ellipsis" direction="left" :label="t.action" :actions="rowActions(r)" :action-args="r" @action="onRowAction"></DropdownActions>' +
'                </div>' +
'              </PkpTableCell>' +
'            </PkpTableRow>' +
'          </PkpTableBody>' +
'        </PkpTable>' +
'      </div>' +

'      <div class="psDir__pagination" v-if="(dataset.lastPage || 1) > 1">' +
'        <span class="psDir__muted">{{ format(t.pageOf, {page: dataset.page || 1, lastPage: dataset.lastPage || 1}) }}</span>' +
'        <PkpPagination :current-page="dataset.page || 1" :last-page="dataset.lastPage || 1" :is-loading="loading" @set-page="setPage"></PkpPagination>' +
'      </div>' +
'    </section>' +

'    <section v-if="(dataset.pendingRows || []).length && scope === \'mine\'" class="psDir__panel" aria-labelledby="ps-dir-proof">' +
'      <h2 id="ps-dir-proof" class="psDir__heading">{{ t.proofSectionTitle }}</h2>' +
'      <p class="psDir__note">{{ t.proofSectionDescription }}</p>' +
'      <div class="psDir__tableWrap">' +
'        <PkpTable :aria-label="t.proofSectionTitle">' +
'          <PkpTableHeader>' +
'            <PkpTableColumn>{{ t.submission }}</PkpTableColumn>' +
'            <PkpTableColumn>{{ t.feeType }}</PkpTableColumn>' +
'            <PkpTableColumn>{{ t.amount }}</PkpTableColumn>' +
'            <PkpTableColumn>{{ t.proofLabel }}</PkpTableColumn>' +
'          </PkpTableHeader>' +
'          <PkpTableBody>' +
'            <PkpTableRow v-for="r in dataset.pendingRows" :key="\'proof-\' + r.key">' +
'              <PkpTableCell :full-width-truncated="true" class="psDir__cell--submission">' +
'                <div class="psDir__submissionLine"><span class="psDir__idPill">#{{ r.submission_id }}</span><span class="psDir__titleText" :title="r.title">{{ r.title }}</span></div>' +
'              </PkpTableCell>' +
'              <PkpTableCell :fit-content="true"><span class="psDir__tag">{{ r.fee_type }}</span></PkpTableCell>' +
'              <PkpTableCell :fit-content="true"><span class="psDir__amount">{{ r.currency }} {{ r.amount }}</span></PkpTableCell>' +
'              <PkpTableCell :fit-content="true">' +
'                <form class="psDir__proofForm" method="post" enctype="multipart/form-data" :action="c.submitProofUrl">' +
'                  <input type="hidden" name="csrfToken" :value="c.csrfToken">' +
'                  <input type="hidden" name="queuedPaymentId" :value="r.queued_payment_id">' +
'                  <div class="psDir__proofMetaInputs">' +
'                    <input type="text" name="payerName" :placeholder="t[\'proof.payerName\']">' +
'                    <input type="text" name="transactionRef" :placeholder="t[\'proof.transactionRef\']">' +
'                    <input type="date" name="paymentDate" :aria-label="t[\'proof.paymentDate\']">' +
'                  </div>' +
'                  <div class="psDir__proofFileRow">' +
'                    <label class="psDir__srOnly" :for="\'paymentProof-\' + r.queued_payment_id">{{ t.proofLabel }}</label>' +
'                    <input :id="\'paymentProof-\' + r.queued_payment_id" type="file" name="paymentProof" accept="application/pdf,image/jpeg,image/png" required>' +
'                    <PkpButton @click="submitParentForm($event, true)">{{ t.submitProof }}</PkpButton>' +
'                  </div>' +
'                </form>' +
'                <span v-if="r.proof_submitted_at" class="psDir__sub">{{ t.proofSubmitted }}: {{ r.proof_submitted_at }} ({{ r.proof_file_name }})</span>' +
'              </PkpTableCell>' +
'            </PkpTableRow>' +
'          </PkpTableBody>' +
'        </PkpTable>' +
'      </div>' +
'    </section>' +
'  </div>' +

// ================= Tab 2: Revenue & Analytics =================
'  <div v-if="canShowAnalytics" v-show="tab === \'analytics\'" role="tabpanel">' +
'    <section class="psDir__panel">' +
'      <h2 class="psDir__heading">{{ t[\'analytics.kpisHeading\'] }}</h2>' +
'      <ul class="psDir__kpis">' +
'        <li class="psDir__kpi">' +
'          <span class="psDir__kpiValue">{{ analytics.collectionRate === null ? \'–\' : analytics.collectionRate + \'%\' }}</span>' +
'          <span>{{ t[\'analytics.collectionRate\'] }}</span>' +
'          <span class="psDir__meter" aria-hidden="true"><span :style="{width: (analytics.collectionRate || 0) + \'%\'}"></span></span>' +
'        </li>' +
'        <li class="psDir__kpi">' +
'          <span class="psDir__kpiValue">{{ analytics.waiverRate === null ? \'–\' : analytics.waiverRate + \'%\' }}</span>' +
'          <span>{{ t[\'analytics.waiverRate\'] }}</span>' +
'          <span class="psDir__meter" aria-hidden="true"><span :style="{width: (analytics.waiverRate || 0) + \'%\'}"></span></span>' +
'        </li>' +
'        <li class="psDir__kpi">' +
'          <span class="psDir__kpiValue">{{ analytics.averageDaysToPay === null ? \'–\' : format(t[\'analytics.days\'], {days: analytics.averageDaysToPay}) }}</span>' +
'          <span>{{ t[\'analytics.avgDaysToPay\'] }}</span>' +
'        </li>' +
'        <li class="psDir__kpi">' +
'          <span class="psDir__kpiValue">{{ (analytics.pendingAmountByCurrency && analytics.pendingAmountByCurrency.length) ? analytics.pendingAmountByCurrency.map(function(x){return x.currency + \' \' + x.amount;}).join(\' · \') : \'0.00\' }}</span>' +
'          <span>{{ t[\'analytics.pendingVolume\'] }}</span>' +
'        </li>' +
'        <li class="psDir__kpi">' +
'          <span class="psDir__kpiValue">{{ stats.total_overdue || 0 }}</span>' +
'          <span>{{ t[\'analytics.overdueCount\'] }}</span>' +
'        </li>' +
'      </ul>' +
'    </section>' +

'    <section class="psDir__panel">' +
'      <h2 class="psDir__heading">{{ t[\'analytics.byFeeType\'] }}</h2>' +
'      <div class="psDir__tableWrap">' +
'        <PkpTable :aria-label="t[\'analytics.byFeeType\']">' +
'          <PkpTableHeader>' +
'            <PkpTableColumn>{{ t.feeType }}</PkpTableColumn>' +
'            <PkpTableColumn>{{ t.pending }}</PkpTableColumn>' +
'            <PkpTableColumn>{{ t.paid }}</PkpTableColumn>' +
'            <PkpTableColumn>{{ t.waived }}</PkpTableColumn>' +
'            <PkpTableColumn>{{ t.totalAmountPaid }}</PkpTableColumn>' +
'          </PkpTableHeader>' +
'          <PkpTableBody :empty-text="t.noPaymentRecordsDescription">' +
'            <PkpTableRow v-for="row in (analytics.byFeeType || [])" :key="row.id">' +
'              <PkpTableCell><span class="psDir__tag">{{ row.label }}</span></PkpTableCell>' +
'              <PkpTableCell>{{ row.pending }}</PkpTableCell>' +
'              <PkpTableCell>{{ row.paid }}</PkpTableCell>' +
'              <PkpTableCell>{{ row.waived }}</PkpTableCell>' +
'              <PkpTableCell><span class="psDir__amount">{{ row.totalPaidFormatted }}</span></PkpTableCell>' +
'            </PkpTableRow>' +
'          </PkpTableBody>' +
'        </PkpTable>' +
'      </div>' +
'    </section>' +

'    <div class="psDir__grid2">' +
'      <section class="psDir__panel">' +
'        <h2 class="psDir__heading">{{ t[\'analytics.byMethod\'] }}</h2>' +
'        <div class="psDir__tableWrap">' +
'          <PkpTable :aria-label="t[\'analytics.byMethod\']">' +
'            <PkpTableHeader>' +
'              <PkpTableColumn>{{ t.paymentMethod }}</PkpTableColumn>' +
'              <PkpTableColumn>{{ t.paid }}</PkpTableColumn>' +
'              <PkpTableColumn>{{ t.amount }}</PkpTableColumn>' +
'            </PkpTableHeader>' +
'            <PkpTableBody :empty-text="t.noPaymentRecordsDescription">' +
'              <PkpTableRow v-for="row in (analytics.byMethod || [])" :key="row.method">' +
'                <PkpTableCell>{{ row.method }}</PkpTableCell>' +
'                <PkpTableCell>{{ row.count }}</PkpTableCell>' +
'                <PkpTableCell><span class="psDir__amount">{{ row.totalFormatted }}</span></PkpTableCell>' +
'              </PkpTableRow>' +
'            </PkpTableBody>' +
'          </PkpTable>' +
'        </div>' +
'      </section>' +

'      <section class="psDir__panel">' +
'        <h2 class="psDir__heading">{{ t[\'analytics.byMonth\'] }}</h2>' +
'        <div class="psDir__tableWrap">' +
'          <PkpTable :aria-label="t[\'analytics.byMonth\']">' +
'            <PkpTableHeader>' +
'              <PkpTableColumn>{{ t[\'analytics.month\'] }}</PkpTableColumn>' +
'              <PkpTableColumn>{{ t.paid }}</PkpTableColumn>' +
'              <PkpTableColumn>{{ t.amount }}</PkpTableColumn>' +
'            </PkpTableHeader>' +
'            <PkpTableBody :empty-text="t.noPaymentRecordsDescription">' +
'              <PkpTableRow v-for="row in (analytics.byMonth || [])" :key="row.month">' +
'                <PkpTableCell><span class="psDir__nowrap">{{ row.month }}</span></PkpTableCell>' +
'                <PkpTableCell>{{ row.count }}</PkpTableCell>' +
'                <PkpTableCell><span class="psDir__amount">{{ row.totalFormatted }}</span></PkpTableCell>' +
'              </PkpTableRow>' +
'            </PkpTableBody>' +
'          </PkpTable>' +
'        </div>' +
'      </section>' +
'    </div>' +
'  </div>' +

// ================= Tab 3: Payment Methods & Guidelines =================
'  <div v-show="tab === \'guidelines\'" role="tabpanel">' +
'    <section class="psDir__panel" aria-labelledby="ps-dir-guidelines">' +
'      <div class="psDir__guidelinesHeader">' +
'        <div>' +
'          <h2 id="ps-dir-guidelines" class="psDir__heading">{{ t.paymentGuidelines }}</h2>' +
'          <p class="psDir__note">{{ t.paymentGuideline }}</p>' +
'        </div>' +
'        <PkpButton v-if="c.canManagePayments" :is-primary="true" @click="openMethodModal(null)">+ {{ t[\'methods.addButton\'] }}</PkpButton>' +
'      </div>' +

'      <div v-if="scope === \'mine\' && (dataset.pendingRows || []).length" class="psDir__pendingBanner">' +
'        <div class="psDir__pendingBannerHead">' +
'          <div>' +
'            <h3 class="psDir__subheading">{{ t[\'guidelines.pendingHeading\'] }}</h3>' +
'            <p class="psDir__note">{{ t[\'guidelines.pendingNote\'] }}</p>' +
'          </div>' +
'          <PkpButton :is-primary="true" size-variant="compact" @click="goToProofUpload">{{ t[\'guidelines.goToProof\'] }}</PkpButton>' +
'        </div>' +
'        <ul class="psDir__pendingList">' +
'          <li v-for="r in dataset.pendingRows" :key="\'g-\' + r.key" class="psDir__pendingItem">' +
'            <div class="psDir__pendingInfo">' +
'              <span class="psDir__idPill">#{{ r.submission_id }}</span>' +
'              <span class="psDir__pendingTitle" :title="r.title">{{ r.title }}</span>' +
'              <span class="psDir__tag">{{ r.fee_type }}</span>' +
'            </div>' +
'            <div class="psDir__pendingMeta">' +
'              <span class="psDir__amount">{{ r.currency }} {{ r.amount }}</span>' +
'              <button type="button" class="psDir__copyBtn" :class="{\'is-copied\': copiedKey === \'ref-\' + r.submission_id}" @click="copyText(\'#\' + r.submission_id, \'ref-\' + r.submission_id)">{{ copiedKey === \'ref-\' + r.submission_id ? t[\'guidelines.copied\'] : format(t[\'guidelines.copyRef\'], {id: r.submission_id}) }}</button>' +
'              <a class="psDir__inlineLink" :href="receiptHref(r)" target="_blank" rel="noopener">{{ t[\'receipt.openInvoice\'] }} ↗</a>' +
'            </div>' +
'          </li>' +
'        </ul>' +
'      </div>' +

'      <ol class="psDir__steps" :aria-label="t[\'guidelines.stepsTitle\']">' +
'        <li class="psDir__step">' +
'          <span class="psDir__stepTitle">{{ t[\'guidelines.step1Title\'] }}</span>' +
'          <span class="psDir__stepDesc">{{ t[\'guidelines.step1Desc\'] }}</span>' +
'        </li>' +
'        <li class="psDir__step">' +
'          <span class="psDir__stepTitle">{{ t[\'guidelines.step2Title\'] }}</span>' +
'          <span class="psDir__stepDesc">{{ t[\'guidelines.step2Desc\'] }}</span>' +
'        </li>' +
'        <li class="psDir__step">' +
'          <span class="psDir__stepTitle">{{ t[\'guidelines.step3Title\'] }}</span>' +
'          <span class="psDir__stepDesc">{{ t[\'guidelines.step3Desc\'] }}</span>' +
'        </li>' +
'      </ol>' +

'      <div v-if="hasAnyMethod" class="psDir__methodGrid">' +
'        <article v-for="m in paymentMethods" :key="m.id" class="psDir__methodCard">' +
'          <div class="psDir__methodCardHead">' +
'            <div class="psDir__methodCardTitleRow">' +
'              <h3 class="psDir__methodCardTitle">{{ m.title }}</h3>' +
'              <span v-if="m.badge" class="psDir__methodBadge">{{ m.badge }}</span>' +
'            </div>' +
'            <div v-if="c.canManagePayments" class="psDir__methodCardActions">' +
'              <button type="button" class="psDir__copyBtn" @click="openMethodModal(m)">{{ t[\'methods.editButton\'] }}</button>' +
'              <button type="button" class="psDir__copyBtn psDir__copyBtn--danger" @click="deleteMethodAction(m)">{{ t[\'methods.deleteButton\'] }}</button>' +
'            </div>' +
'          </div>' +
'          <p v-if="m.subtitle" class="psDir__methodCardSub">{{ m.subtitle }}</p>' +

'          <template v-if="m.actionUrl">' +
'            <div v-if="isPayPalMethod(m)" class="psDir__logos">' +
'              <img v-if="!paypalImgFailed" src="https://www.paypalobjects.com/images/Debit_Credit_APM.svg" :alt="t.payPalCardsAlt" @error="paypalImgFailed = true">' +
'              <span v-else class="psDir__cardFallback">{{ t[\'guidelines.cardsSupported\'] }}</span>' +
'            </div>' +
'            <div class="psDir__onlineActions">' +
'              <a class="psDir__primaryLink" :href="m.actionUrl" target="_blank" rel="noopener noreferrer">{{ m.actionLabel || t.openPayPal }} <span aria-hidden="true">↗</span></a>' +
'              <button type="button" class="psDir__copyBtn psDir__copyBtn--lg" :class="{\'is-copied\': copiedKey === \'url-\' + m.id}" @click="copyText(m.actionUrl, \'url-\' + m.id)">{{ copiedKey === \'url-\' + m.id ? t[\'guidelines.copied\'] : t[\'guidelines.copyLink\'] }}</button>' +
'            </div>' +
'          </template>' +

'          <dl v-if="(m.fields || []).length" class="psDir__dl psDir__dl--card">' +
'            <div v-for="(row, rIdx) in m.fields" :key="m.id + \'-f-\' + rIdx" class="psDir__dlRow">' +
'              <dt>{{ row.label }}</dt>' +
'              <dd>' +
'                <span :class="{\'psDir__mono\': row.mono}">{{ row.value }}</span>' +
'                <button v-if="row.copyable" type="button" class="psDir__copyBtn" :class="{\'is-copied\': copiedKey === m.id + \'-\' + rIdx}" @click="copyText(row.value, m.id + \'-\' + rIdx)">{{ copiedKey === m.id + \'-\' + rIdx ? t[\'guidelines.copied\'] : t[\'guidelines.copy\'] }}</button>' +
'              </dd>' +
'            </div>' +
'          </dl>' +

'          <div v-if="(m.fields || []).length > 1" class="psDir__methodCardFooter">' +
'            <button type="button" class="psDir__copyBtn" :class="{\'is-copied\': copiedKey === \'all-\' + m.id}" @click="copyAllMethodDetails(m)">{{ copiedKey === \'all-\' + m.id ? t[\'guidelines.copied\'] : t[\'guidelines.copyAll\'] }}</button>' +
'          </div>' +
'        </article>' +
'      </div>' +
'      <p v-else-if="!c.manualInstructions" class="psDir__note">{{ t.noPaymentMethodConfigured }}</p>' +

'      <div class="psDir__helpGrid">' +
'        <div class="psDir__helpCard">' +
'          <h3 class="psDir__subheading">{{ t[\'guidelines.policyHeading\'] }}</h3>' +
'          <p class="psDir__note">{{ c.enableWaiverRequests ? t[\'guidelines.waiversEnabledNote\'] : t[\'guidelines.waiversDisabledNote\'] }}</p>' +
'          <p class="psDir__note">{{ t[\'guidelines.proofFormatsNote\'] }}</p>' +
'        </div>' +
'        <div v-if="billingContact.email" class="psDir__helpCard">' +
'          <h3 class="psDir__subheading">{{ t[\'guidelines.billingHeading\'] }}</h3>' +
'          <p class="psDir__note">{{ t[\'guidelines.billingNote\'] }}</p>' +
'          <p class="psDir__billingLink"><a :href="\'mailto:\' + billingContact.email">{{ billingContact.name ? billingContact.name + \' · \' + billingContact.email : billingContact.email }}</a></p>' +
'        </div>' +
'      </div>' +

'      <div v-if="c.manualInstructions" class="psDir__manualBox">' +
'        <h3 class="psDir__subheading">{{ t.manualInstructionsHeading }}</h3>' +
'        <div v-html="c.manualInstructions"></div>' +
'      </div>' +
'    </section>' +
'  </div>' +

'  <div v-if="showMethodModal" class="psDir__modalBackdrop" @click.self="closeMethodModal">' +
'    <div class="psDir__modal" role="dialog" aria-modal="true" aria-labelledby="ps-method-modal-title">' +
'      <div class="psDir__modalHead">' +
'        <h3 id="ps-method-modal-title" class="psDir__heading">{{ methodForm.id ? t[\'methods.editTitle\'] : t[\'methods.addTitle\'] }}</h3>' +
'        <button type="button" class="psDir__modalClose" :aria-label="t.cancel" @click="closeMethodModal">×</button>' +
'      </div>' +
'      <form class="psDir__modalBody" @submit.prevent="saveMethodAction">' +
'        <div v-if="methodFormError" class="psDir__error" role="alert"><span>{{ methodFormError }}</span></div>' +
'        <div class="psDir__modalGrid2">' +
'          <div class="psDir__field">' +
'            <label for="ps-m-type">{{ t[\'methods.typeLabel\'] }}</label>' +
'            <select id="ps-m-type" v-model="methodForm.type">' +
'              <option value="bank">{{ t[\'methods.typeBank\'] }}</option>' +
'              <option value="online">{{ t[\'methods.typeOnline\'] }}</option>' +
'              <option value="international">{{ t[\'methods.typeInternational\'] }}</option>' +
'              <option value="custom">{{ t[\'methods.typeCustom\'] }}</option>' +
'            </select>' +
'          </div>' +
'          <div class="psDir__field">' +
'            <label for="ps-m-badge">{{ t[\'methods.badgeLabel\'] }}</label>' +
'            <input id="ps-m-badge" type="text" v-model="methodForm.badge" :placeholder="t[\'methods.badgePlaceholder\']">' +
'          </div>' +
'        </div>' +
'        <div class="psDir__field">' +
'          <label for="ps-m-title">{{ t[\'methods.titleLabel\'] }} *</label>' +
'          <input id="ps-m-title" type="text" v-model="methodForm.title" :placeholder="t[\'methods.titlePlaceholder\']" required>' +
'        </div>' +
'        <div class="psDir__field">' +
'          <label for="ps-m-sub">{{ t[\'methods.subtitleLabel\'] }}</label>' +
'          <input id="ps-m-sub" type="text" v-model="methodForm.subtitle" :placeholder="t[\'methods.subtitlePlaceholder\']">' +
'        </div>' +
'        <div class="psDir__modalGrid2">' +
'          <div class="psDir__field">' +
'            <label for="ps-m-url">{{ t[\'methods.actionUrlLabel\'] }}</label>' +
'            <input id="ps-m-url" type="url" v-model="methodForm.actionUrl" :placeholder="t[\'methods.actionUrlPlaceholder\']">' +
'          </div>' +
'          <div class="psDir__field">' +
'            <label for="ps-m-btn">{{ t[\'methods.actionLabelLabel\'] }}</label>' +
'            <input id="ps-m-btn" type="text" v-model="methodForm.actionLabel" :placeholder="t[\'methods.actionLabelPlaceholder\']">' +
'          </div>' +
'        </div>' +
'        <div class="psDir__modalFieldsSection">' +
'          <div class="psDir__modalFieldsHead">' +
'            <span class="psDir__subheading">{{ t[\'methods.fieldsHeading\'] }}</span>' +
'            <button type="button" class="psDir__copyBtn" @click="addMethodField">{{ t[\'methods.addField\'] }}</button>' +
'          </div>' +
'          <div v-for="(f, idx) in methodForm.fields" :key="\'mf-\' + idx" class="psDir__modalFieldRow">' +
'            <input type="text" v-model="f.label" :placeholder="t[\'methods.fieldLabelPlaceholder\']">' +
'            <input type="text" v-model="f.value" :placeholder="t[\'methods.fieldValuePlaceholder\']">' +
'            <div class="psDir__modalFieldOpts">' +
'              <label class="psDir__check"><input type="checkbox" v-model="f.copyable"> {{ t[\'methods.fieldCopyable\'] }}</label>' +
'              <label class="psDir__check"><input type="checkbox" v-model="f.mono"> {{ t[\'methods.fieldMono\'] }}</label>' +
'              <button type="button" class="psDir__copyBtn psDir__copyBtn--danger" @click="removeMethodField(idx)">{{ t[\'methods.removeField\'] }}</button>' +
'            </div>' +
'          </div>' +
'        </div>' +
'        <div class="psDir__modalFoot">' +
'          <PkpButton :disabled="methodSaving" @click="closeMethodModal">{{ t.cancel }}</PkpButton>' +
'          <PkpButton :is-primary="true" :disabled="methodSaving" @click="saveMethodAction">{{ methodSaving ? t[\'methods.saving\'] : t[\'methods.save\'] }}</PkpButton>' +
'        </div>' +
'      </form>' +
'    </div>' +
'  </div>' +
'</div>'
	});
})();
