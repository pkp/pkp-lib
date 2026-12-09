{**
 * templates/submission/review-details.tpl
 *
 * Copyright (c) 2014-2026 Simon Fraser University
 * Copyright (c) 2003-2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * The template in the submission wizard when reviewing the details step.
 *}
{foreach from=$locales item=$locale key=$localeKey}
    <div class="submissionWizard__reviewPanel">
        <div class="submissionWizard__reviewPanel__header">
            <h3 id="review{$step.id|escape}">
                {if count($locales) > 1}
                    {translate key="common.withParenthesis" item=$step.reviewName|escape inParenthesis=$locale}
                {else}
                    {$step.reviewName|escape}
                {/if}
            </h3>
            <pkp-button
                aria-describedby="review{$step.id|escape}"
                class="submissionWizard__reviewPanel__edit"
                @click="openStep('{$step.id|escape}')"
            >
                {translate key="common.edit"}
            </pkp-button>
        </div>
        <div
            class="
                submissionWizard__reviewPanel__body
                submissionWizard__reviewPanel__body--{$step.id|escape}
            "
        >
            {include file="/submission/review-publication-field.tpl" prop="title" inLocale=$localeKey name="{translate key="common.title"}" type="html"}
            {if in_array($currentContext->getData('keywords'), [$currentContext::METADATA_REQUEST, $currentContext::METADATA_REQUIRE])}
                {include file="/submission/review-publication-field.tpl" prop="keywords" inLocale=$localeKey name="{translate key="common.keywords"}" type="array" dataField="name"}
            {/if}
            {include file="/submission/review-publication-field.tpl" prop="abstract" inLocale=$localeKey name="{translate key="common.abstract"}" type="html"}
            {if in_array($currentContext->getData('plainLanguageSummary'), [$currentContext::METADATA_REQUEST, $currentContext::METADATA_REQUIRE])}
                {include file="/submission/review-publication-field.tpl" prop="plainLanguageSummary" inLocale=$localeKey name="{translate key="submission.plainLanguageSummary"}" type="html"}
            {/if}

            {if in_array($currentContext->getData('dataCitations'), [$currentContext::METADATA_REQUEST, $currentContext::METADATA_REQUIRE])}
                {if $localeKey === $submission->getData('locale')}

                    <div class="submissionWizard__reviewPanel__item">

                        {assign var=isRequired value=($currentContext->getData('dataCitations') === $currentContext::METADATA_REQUIRE)|json_encode}

                        <notification v-if="publication.dataCitations && !publication.dataCitations.length && {$isRequired}" type="warning" class="submissionWizard__dataCitationsEmptyWarning">
                            <icon icon="Error" class="h-5 w-5" :inline="true"></icon>
                            {translate key="submission.dataCitations.required"}
                        </notification>

                        <h4 class="submissionWizard__reviewPanel__item__header">
                            {translate key="submission.dataCitations"}
                        </h4>

                        <div class="submissionWizard__reviewPanel__item__value">
                            <template v-if="!publication.dataCitations?.length">
                                {translate key="common.noneProvided"}
                            </template>

                            <div
                                v-else
                                v-for="(dataCitation, i) in publication.dataCitations"
                                :key="i"
                                class="submissionWizard__reviewPanel__citation"
                            >
                                {{ dataCitation.title }}
                            </div>
                        </div>
                    </div>
                {/if}
            {/if}

            {if in_array($currentContext->getData('dataAvailability'), [$currentContext::METADATA_REQUEST, $currentContext::METADATA_REQUIRE])}
                {include file="/submission/review-publication-field.tpl" prop="dataAvailability" inLocale=$localeKey name="{translate key="submission.dataAvailability"}" type="html"}
            {/if}


            {if in_array($currentContext->getData('citations'), [$currentContext::METADATA_REQUEST, $currentContext::METADATA_REQUIRE])}
                {if $localeKey === $submission->getData('locale')}
                    <div class="submissionWizard__reviewPanel__item">
                        <template v-if="errors.citationsRaw">
                            <notification
                                v-for="(error, i) in errors.citationsRaw"
                                :key="i"
                                type="warning"
                            >
                                <icon icon="Error" class="h-5 w-5"></icon>
                                {{ error }}
                            </notification>
                        </template>
                        <h4 class="submissionWizard__reviewPanel__item__header">
                            {translate key="submission.citations"}
                        </h4>
                        <div class="submissionWizard__reviewPanel__item__value">
                            <template v-if="!publication.citationsRaw">
                                {translate key="common.noneProvided"}
                            </template>
                            <div
                                v-else
                                v-for="(citation, index) in publication.citationsRaw.trim().split(/(?:\r\n|\r|\n)/g).filter(c => c)"
                                :key="index"
                                class="submissionWizard__reviewPanel__citation"
                            >
                                {{ citation }}
                            </div>
                        </div>
                    </div>
                {/if}
            {/if}

            {if in_array($currentContext->getData('funders'), [$currentContext::METADATA_REQUEST, $currentContext::METADATA_REQUIRE])}
                {if $localeKey === $submission->getData('locale')}

                    <div class="submissionWizard__reviewPanel__item">

                        {assign var=isRequired value=($currentContext->getData('funders') === $currentContext::METADATA_REQUIRE)|json_encode}

                        <notification v-if="submission.funders && !submission.funders.length && {$isRequired}" type="warning" class="submissionWizard__fundersEmptyWarning">
                            <icon icon="Error" class="h-5 w-5" :inline="true"></icon>
                            {translate key="submission.funders.required"}
                        </notification>

                        <h4 class="submissionWizard__reviewPanel__item__header">
                            {translate key="submission.funders"}
                        </h4>

                        <div class="submissionWizard__reviewPanel__item__value">
                            <template v-if="!submission.funders?.length">
                                {translate key="common.noneProvided"}
                            </template>

                            <div
                                v-else
                                v-for="(funder, i) in submission.funders"
                                :key="i"
                                class="submissionWizard__reviewPanel__funder"
                            >
                                {{ localize(funder.name) }}
                            </div>
                        </div>
                    </div>
                {/if}
            {/if}

            {if in_array($currentContext->getData('fundingStatement'), [$currentContext::METADATA_REQUEST, $currentContext::METADATA_REQUIRE])}
                {include file="/submission/review-publication-field.tpl" prop="fundingStatement" inLocale=$localeKey name="{translate key="submission.fundingStatement"}" type="html"}
            {/if}

            {call_hook name="Template::SubmissionWizard::Section::Review::Details" submission=$submission step=$step.id locale=$localeKey}
        </div>
    </div>
{/foreach}
