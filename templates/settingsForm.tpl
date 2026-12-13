{**
 * plugins/generic/paymentStatus/templates/settingsForm.tpl
 *
 * Copyright (c) 2026
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * Payment Status plugin settings modal form.
 *}
<script type="text/javascript">
	$(function() {ldelim}
		$('#paymentStatusSettingsForm').pkpHandler('$.pkp.controllers.form.AjaxFormHandler');
	{rdelim});
</script>

<form class="pkp_form" id="paymentStatusSettingsForm" method="post" action="{url router=\PKP\core\PKPApplication::ROUTE_COMPONENT op="manage" plugin="paymentstatusplugin" category="generic" verb="settings" save=1}">
	{csrf}
	{include file="controllers/notification/inPlaceNotification.tpl" notificationId="paymentStatusSettingsNotification"}
	{fbvFormArea id="paymentStatusSettingsArea"}
		<p class="pkp_help">{translate key="plugins.generic.paymentStatus.settings.description"}</p>

		{fbvFormSection title="plugins.generic.paymentStatus.settings.workflowTitle"}
			{fbvElement type="text" id="overdueDays" label="plugins.generic.paymentStatus.settings.overdueDays" value=$overdueDays size=$fbvStyles.size.SMALL}
			{fbvElement type="text" id="billingEmail" label="plugins.generic.paymentStatus.settings.billingEmail" value=$billingEmail}
		{/fbvFormSection}

		{fbvFormSection list="true"}
			{fbvElement type="checkbox" id="enableWaiverRequests" label="plugins.generic.paymentStatus.settings.enableWaiverRequests" checked=$enableWaiverRequests|compare:true}
			{fbvElement type="checkbox" id="allowSubEditorAccess" label="plugins.generic.paymentStatus.settings.allowSubEditorAccess" checked=$allowSubEditorAccess|compare:true}
		{/fbvFormSection}

		{fbvFormSection title="plugins.generic.paymentStatus.bankTransfer"}
			{fbvElement type="text" id="bankAccountName" label="plugins.generic.paymentStatus.accountName" value=$bankAccountName}
			{fbvElement type="text" id="bankName" label="plugins.generic.paymentStatus.bankName" value=$bankName}
			{fbvElement type="text" id="bankBranchName" label="plugins.generic.paymentStatus.branchName" value=$bankBranchName}
			{fbvElement type="text" id="bankAccountNumber" label="plugins.generic.paymentStatus.accountNumber" value=$bankAccountNumber}
			{fbvElement type="text" id="bankSwiftCode" label="plugins.generic.paymentStatus.swiftCode" value=$bankSwiftCode}
			{fbvElement type="text" id="bankAddress" label="plugins.generic.paymentStatus.address" value=$bankAddress}
			{fbvElement type="text" id="bankCountry" label="plugins.generic.paymentStatus.country" value=$bankCountry}
		{/fbvFormSection}

		{fbvFormSection title="plugins.generic.paymentStatus.onlinePayment"}
			{fbvElement type="text" id="paypalUrl" label="plugins.generic.paymentStatus.settings.paypalUrl" value=$paypalUrl}
		{/fbvFormSection}

		{fbvFormSection title="plugins.generic.paymentStatus.internationalTransfer"}
			{fbvElement type="text" id="intlProviders" label="plugins.generic.paymentStatus.settings.intlProviders" value=$intlProviders}
			{fbvElement type="text" id="intlName" label="plugins.generic.paymentStatus.name" value=$intlName}
			{fbvElement type="text" id="intlAddress" label="plugins.generic.paymentStatus.address" value=$intlAddress}
			{fbvElement type="text" id="intlContactNumber" label="plugins.generic.paymentStatus.contactNumber" value=$intlContactNumber}
			{fbvElement type="text" id="intlCountry" label="plugins.generic.paymentStatus.country" value=$intlCountry}
		{/fbvFormSection}
	{/fbvFormArea}
	{fbvFormButtons submitText="common.save"}
</form>
