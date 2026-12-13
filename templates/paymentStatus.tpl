{**
 * plugins/generic/paymentStatus/templates/paymentStatus.tpl
 *
 * Copyright (c) 2026
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * Payment Status backend dashboard page template, fed by the state set in PaymentStatusHandler.
 *}
{extends file="layouts/backend.tpl"}

{block name="page"}
	<h1 class="app__pageHeading">
		{$pageTitle|escape}
	</h1>

	<payment-status-page :config="paymentStatus"></payment-status-page>
{/block}
