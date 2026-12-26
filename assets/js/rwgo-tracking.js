/**
 * Geo Optimise front-end: experiment-scoped goals, data-* stamps, optional page-view.
 */
(function () {
	'use strict';

	var cfg = typeof rwgoTracking === 'undefined' ? null : rwgoTracking;
	if (!cfg || cfg.measure === false || !cfg.experiments || !cfg.experiments.length) {
		return;
	}

	// Cached HTML must not supply the goal nonce. It is fetched from restNonceUrl.
	cfg.nonce = '';
	var nonceReady = false;
	var noncePending = [];

	if (typeof window !== 'undefined') {
		window.rwgoTrackingStrictBinding = !!cfg.strictBinding;
	}

	var strictBinding = !!cfg.strictBinding;
	var pageContextId = cfg.pageContextId || 0;

	function findExperiment(experimentKey) {
		var k = experimentKey || '';
		for (var i = 0; i < cfg.experiments.length; i++) {
			if (cfg.experiments[i].experimentKey === k) {
				return cfg.experiments[i];
			}
		}
		return null;
	}

	/** When data-rwgo-experiment-key was not stamped (timing/CSS), resolve from localized goals. */
	function findExperimentKeyForGoalHandler(goalId, handlerId) {
		if (!goalId || !handlerId || !cfg.experiments || !cfg.experiments.length) {
			return '';
		}
		var gi = String(goalId);
		var hi = String(handlerId);
		var i;
		var j;
		var k;
		for (i = 0; i < cfg.experiments.length; i++) {
			var exp = cfg.experiments[i];
			if (!exp || !exp.goals) {
				continue;
			}
			for (j = 0; j < exp.goals.length; j++) {
				var g = exp.goals[j];
				if (!g || String(g.goal_id) !== gi) {
					continue;
				}
				var handlers = g.handlers || [];
				for (k = 0; k < handlers.length; k++) {
					var h = handlers[k];
					if (h && String(h.handler_id) === hi) {
						return exp.experimentKey || '';
					}
				}
			}
		}
		return '';
	}

	function getAttr(el, name) {
		return el && el.getAttribute ? el.getAttribute(name) : null;
	}

	function resolveVariantId(el, exp) {
		var v = getAttr(el, 'data-rwgo-variant-id');
		if (v) {
			return v;
		}
		return exp && exp.resolvedVariant ? exp.resolvedVariant : '';
	}

	function pushDataLayer(detail) {
		var exp = findExperiment(detail.experiment_key || '');
		var testName = '';
		var builder = '';
		var variantLabel = '';
		var goalLabel = '';
		var pubGoalId = detail.goal_id || '';
		if (exp) {
			testName = exp.testName || '';
			builder = exp.builder || '';
			pubGoalId = resolvePublicGoalId(exp, detail.goal_id || '', detail.handler_id || '');
			goalLabel = findGoalLabel(exp, pubGoalId) || '';
			var vid = detail.variant_id || '';
			if (vid && exp.variantLabels && typeof exp.variantLabels === 'object') {
				variantLabel = exp.variantLabels[vid] || '';
			}
		}
		window.dataLayer = window.dataLayer || [];
		window.dataLayer.push({
			event: 'rwgo_goal_fired',
			rwgo_test_name: testName,
			rwgo_experiment_key: detail.experiment_key || '',
			rwgo_variant_id: detail.variant_id || '',
			rwgo_variant_label: variantLabel,
			rwgo_goal_id: pubGoalId,
			rwgo_goal_label: goalLabel,
			rwgo_handler_id: detail.handler_id || '',
			rwgo_element_key: detail.element_key || '',
			rwgo_page_context_id: detail.page_context_id || 0,
			rwgo_builder: builder
		});
	}

	function dispatchInternal(detail) {
		try {
			window.dispatchEvent(new CustomEvent('rwgo:goal', { detail: detail }));
		} catch (e) {
			/* ignore */
		}
		if (typeof window.jQuery !== 'undefined') {
			window.jQuery(document).trigger('rwgo:goal', [detail]);
		}
	}

	function newEventInstanceId() {
		return 'evt_' + (Date.now().toString(36) + Math.random().toString(36).slice(2, 14)).slice(0, 48);
	}

	function findGoalType(exp, goalId) {
		if (!exp || !exp.goals || !goalId) {
			return '';
		}
		var i;
		for (i = 0; i < exp.goals.length; i++) {
			var g = exp.goals[i];
			if (!g) {
				continue;
			}
			if (g.goal_id === goalId) {
				return g.goal_type || '';
			}
			if (g.logical_goal_id === goalId) {
				return g.goal_type || '';
			}
		}
		return '';
	}

	function findGoalLabel(exp, goalId) {
		if (!exp || !exp.goals || !goalId) {
			return '';
		}
		var i;
		for (i = 0; i < exp.goals.length; i++) {
			var g = exp.goals[i];
			if (!g) {
				continue;
			}
			if (g.goal_id === goalId) {
				return g.label || g.goal_id || '';
			}
			if (g.logical_goal_id === goalId) {
				return g.label || g.logical_goal_id || '';
			}
		}
		return '';
	}

	/** When using per-variant mapping, use logical primary id in dataLayer (matches stored conversions). */
	function resolvePublicGoalId(exp, goalId, handlerId) {
		if (!exp || !goalId || !handlerId) {
			return goalId;
		}
		var i;
		for (i = 0; i < (exp.goals || []).length; i++) {
			var g = exp.goals[i];
			if (!g || g.goal_id !== goalId) {
				continue;
			}
			var handlers = g.handlers || [];
			var j;
			for (j = 0; j < handlers.length; j++) {
				var h = handlers[j];
				if (h && h.handler_id === handlerId && g.logical_goal_id) {
					return g.logical_goal_id;
				}
			}
		}
		return goalId;
	}

	function rwgoLog() {
		if (typeof window === 'undefined' || !window.console) {
			return;
		}
		var fn = cfg.trackClientDebug ? window.console.log : function () {};
		try {
			fn.apply(window.console, arguments);
		} catch (e1) {
			/* ignore */
		}
	}

	function rwgoWarn() {
		if (typeof window === 'undefined' || !window.console || !window.console.warn) {
			return;
		}
		try {
			window.console.warn.apply(window.console, arguments);
		} catch (e2) {
			/* ignore */
		}
	}

	function persistToRest(detail) {
		if (!cfg.persistClientGoals || !cfg.restUrl) {
			if (cfg.trackClientDebug) {
				rwgoWarn('[RWGO] Client goal not sent — check persistClientGoals and restUrl.', {
					persistClientGoals: cfg.persistClientGoals,
					hasRestUrl: !!cfg.restUrl
				});
			}
			return;
		}
		if (!nonceReady) {
			noncePending.push(detail);
			return;
		}
		if (!cfg.nonce) {
			if (cfg.trackClientDebug) {
				rwgoWarn('[RWGO] Client goal not sent — fresh nonce unavailable.', {
					hasNonce: false
				});
			}
			return;
		}
		var vid = detail.variant_id != null ? String(detail.variant_id).trim() : '';
		if (!vid) {
			rwgoWarn(
				'[RWGO] Goal not sent: empty variant_id. Server must set resolvedVariant for this URL (experiment page IDs / assignment). Enable RWGO_TRACKING_DEBUG or check Reports → diagnostics.',
				detail.experiment_key,
				detail.goal_id
			);
			return;
		}
		var body = {
			nonce: cfg.nonce,
			experiment_key: detail.experiment_key || '',
			goal_id: detail.goal_id || '',
			handler_id: detail.handler_id || '',
			variant_id: detail.variant_id || '',
			page_context_id: detail.page_context_id || 0,
			page_variant_post_id: detail.page_variant_post_id != null ? detail.page_variant_post_id : (detail.page_context_id || 0),
			goal_type: detail.goal_type || '',
			goal_label: detail.goal_label || '',
			element_fingerprint: detail.element_fingerprint || '',
			element_key: detail.element_key || '',
			event_instance_id: detail.event_instance_id || ''
		};
		var json = JSON.stringify(body);
		// Use fetch first: check response.ok — WordPress returns 4xx JSON bodies without throwing.
		if (typeof fetch !== 'undefined') {
			fetch(cfg.restUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json' },
				body: json,
				keepalive: true
			})
				.then(function (response) {
					if (response.ok) {
						if (cfg.trackClientDebug) {
							rwgoLog('[RWGO] Goal stored (HTTP ' + response.status + ')', detail.experiment_key, detail.goal_id);
						}
						return;
					}
					return response
						.json()
						.then(function (errBody) {
							var code = errBody && errBody.code ? errBody.code : '';
							var msg = errBody && errBody.message ? errBody.message : response.statusText || 'Error';
							rwgoWarn('[RWGO] Goal REST rejected (' + response.status + ')', code || 'unknown_code', msg, errBody);
						})
						.catch(function () {
							rwgoWarn('[RWGO] Goal REST rejected (' + response.status + ')', 'non_json_body');
						});
				})
				.catch(function (err) {
					rwgoWarn('[RWGO] Goal REST network/fetch error', err);
				});
			return;
		}
		if (typeof navigator !== 'undefined' && navigator.sendBeacon) {
			try {
				navigator.sendBeacon(cfg.restUrl, new Blob([json], { type: 'application/json' }));
			} catch (e1) {
				/* ignore */
			}
		}
	}

	window.rwgoFireGoal = function (experimentKey, goalId, handlerId, variantId, extra) {
		var exp = findExperiment(experimentKey);
		var detail = {
			experiment_key: experimentKey,
			goal_id: goalId,
			handler_id: handlerId,
			variant_id: variantId || '',
			page_context_id: pageContextId,
			source: 'geo_optimise'
		};
		if (extra && typeof extra === 'object') {
			for (var k in extra) {
				if (Object.prototype.hasOwnProperty.call(extra, k)) {
					detail[k] = extra[k];
				}
			}
		}
		if (!detail.event_instance_id) {
			detail.event_instance_id = newEventInstanceId();
		}
		if (!detail.goal_type && exp) {
			detail.goal_type = findGoalType(exp, resolvePublicGoalId(exp, goalId, handlerId));
		}
		if (detail.page_variant_post_id == null) {
			detail.page_variant_post_id = pageContextId;
		}
		if (exp && exp.experimentId) {
			detail.experiment_id = exp.experimentId;
		}
		pushDataLayer(detail);
		dispatchInternal(detail);
		persistToRest(detail);
	};

	function pvDedupeKey(experimentKey, goalId, handlerId) {
		return 'rwgo_pv_' + experimentKey + '_' + goalId + '_' + handlerId;
	}

	function escapeAttr(s) {
		if (s == null) {
			return '';
		}
		return String(s).replace(/\\/g, '\\\\').replace(/"/g, '\\"');
	}

	function stampExperimentBindings() {
		cfg.experiments.forEach(function (exp) {
			var expKey = exp.experimentKey;
			if (!expKey || !exp.goals) {
				return;
			}
			exp.goals.forEach(function (goal) {
				if (!goal) {
					return;
				}
				var handlers = goal.handlers || [];
				handlers.forEach(function (h) {
					var ht = h.handler_type;
					if (!ht && goal.goal_type === 'click') {
						ht = 'click';
					}
					if (!ht && goal.goal_type === 'form_submit') {
						ht = 'form_submit';
					}
					// Experiment meta uses goal_type "click"; some paths may still send UI keys (e.g. cta_click) on goals.
					if (!ht && goal.goal_type && goal.goal_type !== 'page_view') {
						ht = goal.goal_type === 'form_submit' ? 'form_submit' : 'click';
					}
					h = Object.assign({}, h, { handler_type: ht });
					if (!h.handler_type || (h.handler_type !== 'click' && h.handler_type !== 'form_submit')) {
						return;
					}
					var gid = goal.goal_id;
					var hid = h.handler_id;
					if (!gid || !hid) {
						return;
					}
					var sel = '[data-rwgo-goal-id="' + escapeAttr(gid) + '"][data-rwgo-handler-id="' + escapeAttr(hid) + '"]';
					var nodes = document.querySelectorAll(sel);
					var i;
					for (i = 0; i < nodes.length; i++) {
						nodes[i].setAttribute('data-rwgo-experiment-key', expKey);
					}
				});
			});
		});
	}

	/**
	 * Stamp data-rwgo-experiment-key on any element that already has goal+handler from the builder
	 * but did not match stampExperimentBindings() (e.g. selector order / Variant B pair present in cfg).
	 */
	function stampMissingExperimentKeysFromDom() {
		try {
			document.querySelectorAll('[data-rwgo-goal-id][data-rwgo-handler-id]').forEach(function (el) {
				if (el.getAttribute('data-rwgo-experiment-key')) {
					return;
				}
				var g = el.getAttribute('data-rwgo-goal-id');
				var h = el.getAttribute('data-rwgo-handler-id');
				var k = findExperimentKeyForGoalHandler(g, h);
				if (k) {
					el.setAttribute('data-rwgo-experiment-key', k);
				}
			});
		} catch (e1) {
			/* ignore */
		}
	}

	/**
	 * Client exposure signal for GTM/GA4. Server already persists experiment_exposure rows.
	 * Session-deduped so refreshes do not spam dataLayer.
	 */
	function maybeFireExposures() {
		if (!cfg.experiments || !cfg.experiments.length) {
			return;
		}
		cfg.experiments.forEach(function (exp) {
			if (!exp || !exp.experimentKey || !exp.resolvedVariant) {
				return;
			}
			var sk = 'rwgo_exposure_' + exp.experimentKey + '_' + exp.resolvedVariant;
			try {
				if (window.sessionStorage) {
					if (window.sessionStorage.getItem(sk)) {
						return;
					}
					window.sessionStorage.setItem(sk, '1');
				}
			} catch (e0) {
				/* continue without dedupe */
			}
			var variantLabel = '';
			var vid = exp.resolvedVariant || '';
			if (vid && exp.variantLabels && typeof exp.variantLabels === 'object') {
				variantLabel = exp.variantLabels[vid] || '';
			}
			window.dataLayer = window.dataLayer || [];
			window.dataLayer.push({
				event: 'rwgo_experiment_exposure',
				rwgo_test_name: exp.testName || '',
				rwgo_experiment_key: exp.experimentKey || '',
				rwgo_variant_id: vid,
				rwgo_variant_label: variantLabel,
				rwgo_page_context_id: exp.sourcePageId || pageContextId || 0,
				rwgo_builder: exp.builder || ''
			});
		});
	}

	function maybeFirePageViews() {
		if (strictBinding) {
			return;
		}
		try {
			if (!window.sessionStorage) {
				return;
			}
		} catch (e) {
			return;
		}
		cfg.experiments.forEach(function (exp) {
			if (!exp.goals || !exp.goals.length) {
				return;
			}
			exp.goals.forEach(function (goal) {
				if (!goal || goal.goal_type !== 'page_view') {
					return;
				}
				var handlers = goal.handlers || [];
				var h = handlers[0] || {};
				var hid = h.handler_id || '';
				var gid = goal.goal_id || '';
				if (!hid || !gid) {
					return;
				}
				var dest = h.destination_page_id;
				if (dest != null && dest !== '') {
					if (parseInt(dest, 10) !== parseInt(pageContextId, 10)) {
						return;
					}
				}
				var sk = pvDedupeKey(exp.experimentKey, gid, hid);
				try {
					if (window.sessionStorage.getItem(sk)) {
						return;
					}
					window.sessionStorage.setItem(sk, '1');
				} catch (e2) {
					return;
				}
				var vid = exp.resolvedVariant || '';
				window.rwgoFireGoal(exp.experimentKey, gid, hid, vid, {
					element_fingerprint: getAttr(document.body, 'data-rwgo-element-fingerprint') || 'page_view'
				});
			});
		});
	}

	function stampAllowed(el) {
		if (!strictBinding) {
			return true;
		}
		var fp = getAttr(el, 'data-rwgo-element-fingerprint');
		return fp !== null && fp !== '';
	}

	function onClick(e) {
		var el = e.target.closest ? e.target.closest('[data-rwgo-experiment-key]') : null;
		if (!el) {
			el = e.target.closest ? e.target.closest('[data-rwgo-goal-id][data-rwgo-handler-id]') : null;
		}
		if (!el) {
			return;
		}
		var goalId = getAttr(el, 'data-rwgo-goal-id');
		var handlerId = getAttr(el, 'data-rwgo-handler-id');
		var expKey = getAttr(el, 'data-rwgo-experiment-key');
		if (!goalId || !handlerId) {
			return;
		}
		if (!expKey) {
			expKey = findExperimentKeyForGoalHandler(goalId, handlerId);
			if (expKey) {
				try {
					el.setAttribute('data-rwgo-experiment-key', expKey);
				} catch (e0) {
					/* ignore */
				}
			}
		}
		if (!expKey) {
			if (cfg.trackClientDebug) {
				rwgoWarn(
					'[RWGO] Goal click ignored: this goal_id + handler_id is not in the page config, so experiment_key could not be set.',
					goalId,
					handlerId,
					'Re-save the test goal from this page, or use the same Elementor goal label + goal type on Control and Variant B. Console: rwgoInspectTracking()'
				);
			}
			return;
		}
		if (strictBinding && !stampAllowed(el)) {
			if (cfg.trackClientDebug) {
				rwgoWarn('[RWGO] Strict binding blocked click: need data-rwgo-element-fingerprint on the stamped widget.', el);
			}
			return;
		}
		var exp = findExperiment(expKey);
		if (!exp) {
			return;
		}
		var variantId = resolveVariantId(el, exp);
		var fp = getAttr(el, 'data-rwgo-element-fingerprint') || '';
		var gl = getAttr(el, 'data-rwgo-goal-label') || '';
		var ek = getAttr(el, 'data-rwgo-element-key') || '';
		window.rwgoFireGoal(expKey, goalId, handlerId, variantId, {
			element_fingerprint: fp,
			goal_label: gl,
			element_key: ek
		});
	}

	function onSubmit(e) {
		var form = e.target;
		if (!form || form.tagName !== 'FORM' || !form.getAttribute('data-rwgo-experiment-key')) {
			return;
		}
		if (getAttr(form, 'data-rwgo-form-strategy') === 'elementor_success' && getAttr(form, 'data-rwgo-goal-type') === 'form_submit') {
			return;
		}
		var expKey = getAttr(form, 'data-rwgo-experiment-key');
		var goalId = getAttr(form, 'data-rwgo-goal-id');
		var handlerId = getAttr(form, 'data-rwgo-handler-id');
		if (!expKey || !goalId || !handlerId) {
			return;
		}
		if (strictBinding && !stampAllowed(form)) {
			return;
		}
		var exp = findExperiment(expKey);
		if (!exp) {
			return;
		}
		var variantId = resolveVariantId(form, exp);
		var fp = getAttr(form, 'data-rwgo-element-fingerprint') || '';
		var gl = getAttr(form, 'data-rwgo-goal-label') || '';
		var ek = getAttr(form, 'data-rwgo-element-key') || '';
		window.rwgoFireGoal(expKey, goalId, handlerId, variantId, {
			element_fingerprint: fp,
			goal_label: gl,
			element_key: ek
		});
	}

	function stampElementorFormWidgets() {
		document.querySelectorAll('.elementor-widget-form[data-rwgo-goal-id]').forEach(function (wrap) {
			var form = wrap.querySelector('form.elementor-form');
			if (!form) {
				form = wrap.querySelector('form');
			}
			if (!form) {
				return;
			}
			[
				'data-rwgo-goal-id',
				'data-rwgo-goal-label',
				'data-rwgo-goal-type',
				'data-rwgo-handler-id',
				'data-rwgo-builder',
				'data-rwgo-element-fingerprint',
				'data-rwgo-element-key'
			].forEach(function (a) {
				var v = wrap.getAttribute(a);
				if (v && !form.getAttribute(a)) {
					form.setAttribute(a, v);
				}
			});
			if (getAttr(form, 'data-rwgo-goal-type') === 'form_submit') {
				form.setAttribute('data-rwgo-form-strategy', 'elementor_success');
			}
		});
	}

	function bindElementorFormAjaxSuccess() {
		if (typeof window.jQuery === 'undefined') {
			return;
		}
		var $ = window.jQuery;
		$(document).on('submit_success', '.elementor-form', function () {
			var form = this;
			if (getAttr(form, 'data-rwgo-form-strategy') !== 'elementor_success') {
				return;
			}
			if (!form.getAttribute('data-rwgo-experiment-key')) {
				return;
			}
			var expKey = getAttr(form, 'data-rwgo-experiment-key');
			var goalId = getAttr(form, 'data-rwgo-goal-id');
			var handlerId = getAttr(form, 'data-rwgo-handler-id');
			if (!expKey || !goalId || !handlerId) {
				return;
			}
			if (strictBinding && !stampAllowed(form)) {
				return;
			}
			var exp = findExperiment(expKey);
			if (!exp) {
				return;
			}
			var variantId = resolveVariantId(form, exp);
			var fp = getAttr(form, 'data-rwgo-element-fingerprint') || '';
			var gl = getAttr(form, 'data-rwgo-goal-label') || '';
			var ek = getAttr(form, 'data-rwgo-element-key') || '';
			window.rwgoFireGoal(expKey, goalId, handlerId, variantId, {
				element_fingerprint: fp,
				goal_label: gl,
				element_key: ek,
				source: 'elementor_form_success'
			});
		});
	}

	function initTracking() {
		stampElementorFormWidgets();
		stampExperimentBindings();
		stampMissingExperimentKeysFromDom();
		bindElementorFormAjaxSuccess();
		maybeFireExposures();
		maybeFirePageViews();
		document.addEventListener('click', onClick, true);
		document.addEventListener('submit', onSubmit, true);
	}

	/** Expose for debugging when Network shows no POST …/rwgo/v1/goal — run in DevTools console. */
	function exposeDiagnostics() {
		if (typeof window === 'undefined') {
			return;
		}
		window.rwgoInspectTracking = function () {
			if (!cfg) {
				console.warn('[RWGO] rwgoTracking config missing — script not localized for this URL.');
				return;
			}
			var domRows = [];
			document.querySelectorAll('[data-rwgo-goal-id]').forEach(function (node) {
				domRows.push({
					goal_id: node.getAttribute('data-rwgo-goal-id'),
					handler_id: node.getAttribute('data-rwgo-handler-id'),
					experiment_key: node.getAttribute('data-rwgo-experiment-key'),
					tag: node.tagName
				});
			});
			console.log('[RWGO] DOM elements with data-rwgo-goal-id:', domRows.length);
			if (domRows.length) {
				console.table(domRows);
			} else {
				console.warn(
					'[RWGO] No data-rwgo-goal-id on this page — in Elementor, open the CTA widget → Advanced → Geo Optimise → enable "Use as Geo Optimise goal".'
				);
			}
			var cfgRows = [];
			(cfg.experiments || []).forEach(function (ex) {
				var ek = ex.experimentKey || '';
				(ex.goals || []).forEach(function (g) {
					(g.handlers || []).forEach(function (h) {
						if (g && g.goal_id && h && h.handler_id) {
							cfgRows.push({
								experiment_key: ek,
								goal_id: g.goal_id,
								handler_id: h.handler_id
							});
						}
					});
				});
			});
			console.log('[RWGO] Localized config goal/handler pairs:', cfgRows.length);
			console.table(cfgRows);
			console.log('[RWGO] persistClientGoals:', cfg.persistClientGoals, 'restUrl:', cfg.restUrl, 'hasNonce:', !!cfg.nonce, 'strictBinding:', !!cfg.strictBinding, 'trackClientDebug:', !!cfg.trackClientDebug);
		};
	}

	function flushNonceQueue() {
		var queued = noncePending;
		noncePending = [];
		for (var i = 0; i < queued.length; i++) {
			persistToRest(queued[i]);
		}
	}

	function fetchFreshNonce() {
		if (!cfg.restNonceUrl || typeof fetch === 'undefined') {
			nonceReady = true;
			flushNonceQueue();
			return;
		}
		var url = cfg.restNonceUrl;
		var join = url.indexOf('?') === -1 ? '?' : '&';
		url = url + join + 'rwgo_nocache=' + Date.now();
		fetch(url, {
			method: 'GET',
			credentials: 'same-origin',
			cache: 'no-store',
			headers: { Accept: 'application/json' }
		})
			.then(function (r) {
				return r.json();
			})
			.then(function (data) {
				if (data && data.nonce) {
					cfg.nonce = String(data.nonce);
				}
				if (data && data.restUrl) {
					cfg.restUrl = data.restUrl;
					cfg.restExposureUrl = String(data.restUrl).replace(/\/goal\/?$/, '/exposure');
				}
			})
			.catch(function (err) {
				cfg.nonce = '';
				if (cfg.trackClientDebug) {
					rwgoWarn('[RWGO] Fresh nonce fetch failed; goal REST skipped.', err);
				}
			})
			.finally(function () {
				// Goals wait for exposure reports: on a cached page the delivery
				// cookie that conversions are checked against is set by them.
				reportDeliveredExposures().then(function () {
					nonceReady = true;
					flushNonceQueue();
				});
			});
	}

	/**
	 * D1: report each delivered experiment's exposure to the server, once per
	 * arm per UTC day. On an uncached page the server already recorded it and
	 * this is a no-op there; on a page served from a full-page cache it is the
	 * only record, and it sets the delivery cookie conversions are checked
	 * against. Never blocks goals for more than 4 seconds.
	 *
	 * @return {Promise<void>}
	 */
	function reportDeliveredExposures() {
		var url = cfg.restExposureUrl || '';
		if (!url || !cfg.nonce || typeof fetch === 'undefined' || typeof Promise === 'undefined') {
			return Promise.resolve();
		}
		var day = new Date().toISOString().slice(0, 10);
		var sends = [];
		cfg.experiments.forEach(function (exp) {
			if (!exp || !exp.deliveryVerified || !exp.experimentKey || !exp.resolvedVariant || !exp.renderedPageId) {
				return;
			}
			var sk = 'rwgo_dlv_reported_' + exp.experimentKey + '_' + exp.resolvedVariant + '_' + day;
			try {
				if (window.sessionStorage && window.sessionStorage.getItem(sk)) {
					return;
				}
			} catch (e0) {
				/* continue without dedupe */
			}
			sends.push(
				fetch(url, {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify({
						nonce: cfg.nonce,
						experiment_key: exp.experimentKey,
						variant_id: exp.resolvedVariant,
						page_id: exp.renderedPageId
					}),
					keepalive: true
				})
					.then(function (r) {
						return r.ok ? r.json() : null;
					})
					.then(function (body) {
						if (body && (body.recorded || body.reason === 'duplicate')) {
							try {
								if (window.sessionStorage) {
									window.sessionStorage.setItem(sk, '1');
								}
							} catch (e1) {
								/* ignore */
							}
						} else if (cfg.trackClientDebug) {
							rwgoWarn('[RWGO] Exposure not recorded', exp.experimentKey, body && body.reason);
						}
					})
					.catch(function () {
						/* goals still proceed; the server rejects any not delivered */
					})
			);
		});
		if (!sends.length) {
			return Promise.resolve();
		}
		var cap = new Promise(function (resolve) {
			setTimeout(resolve, 4000);
		});
		return Promise.race([Promise.all(sends), cap]).then(function () {});
	}

	function bootstrapTracking() {
		function go() {
			initTracking();
			exposeDiagnostics();
		}
		if (document.readyState === 'loading') {
			document.addEventListener('DOMContentLoaded', go);
		} else {
			go();
		}
	}

	fetchFreshNonce();
	bootstrapTracking();
})();
