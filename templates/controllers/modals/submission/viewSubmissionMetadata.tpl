{**
 * lib/pkp/templates/controllers/modals/submission/viewSubmissionMetadata.tpl
 *
 * Copyright (c) 2014-2021 Simon Fraser University
 * Copyright (c) 2003-2021 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * Display submission metadata.
 *}

{* This window is mounted as a Vue app (see the script below). The submission's text is static
 * content: keep it under v-pre, on a wrapping div or span and not on a heading or a
 * component tag, so that it is displayed as it is. *}
<div id="viewSubmissionMetadata" class="">
	<div v-pre>
		<h3>{$publication->getLocalizedFullTitle(null, 'html')|strip_unsafe_html}</h3>
		{if $authors}<h4>{$authors|escape}</h4>{/if}
		<div class="abstract">
			{$publication->getLocalizedData('abstract')|strip_unsafe_html}
		</div>
	</div>
	{if $additionalMetadata || $dataAvailability}
		<pkp-table>
		{foreach $additionalMetadata as $metadata}
			<pkp-table-row>
				{foreach $metadata as $metadataItem}
					{if $metadataItem@iteration % 2 != 0}
						<pkp-table-cell :is-row-header="true"><span v-pre>{$metadataItem|escape}</span></pkp-table-cell>
					{else}
						<pkp-table-cell><span v-pre>{$metadataItem|escape}</span></pkp-table-cell>
					{/if}
				{/foreach}
			</pkp-table-row>
		{/foreach}
		{if $dataAvailability}
			<pkp-table-row>
				<pkp-table-cell :is-row-header="true">
					{translate key="submission.dataAvailability"}
				</pkp-table-cell>
				<pkp-table-cell>
					<div v-pre>{$dataAvailability|strip_unsafe_html}</div>
				</pkp-table-cell>
			</pkp-table-row>
		{/if}
		</pkp-table>
	{/if}
</div>
<script type="text/javascript">
	pkp.registry.init('viewSubmissionMetadata', 'Page');
</script>
