<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/tools/bridges/DocumentedSettings.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class DocumentedSettings
 *
 * @brief The settings of OJSBR plugins that have no tools of their own (presentational plugins,
 *  themes), so that get_plugin_settings explains them and update_plugin_settings can set a key
 *  the plugin has not stored yet. Secrets are never listed here.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\tools\bridges;

class DocumentedSettings
{
    /** @return array<string, array{category: string, settings: array<string, array{type: string, description: string}>}> by folder */
    public static function all(): array
    {
        $b = fn (string $d) => ['type' => 'bool', 'description' => $d];
        $s = fn (string $d) => ['type' => 'string', 'description' => $d];
        $i = fn (string $d) => ['type' => 'int', 'description' => $d];
        $o = fn (string $d) => ['type' => 'object', 'description' => $d];
        $color = fn (string $d) => ['type' => 'string', 'description' => "{$d} (hex colour, e.g. #1E6292)."];
        return [
            'accessibility' => ['category' => 'blocks', 'settings' => ['seq' => $i('Position among the sidebar blocks.')]],
            'articleMetricsBadges' => ['category' => 'generic', 'settings' => [
                'plumxEnabled' => $b('Show PlumX.'), 'dimensionsEnabled' => $b('Show Dimensions.'), 'altmetricEnabled' => $b('Show Altmetric.'),
                'showInline' => $b('Show on the article page.'), 'showBlock' => $b('Show in a sidebar block.'),
                'inlineHook' => $s('Where on the article page: main, details or footer.'), 'blockTitle' => $s('Title of the block.'),
                'plumxWidgetType' => $s('plumx-summary, plumx-details or plumx-plum-print-popup.'), 'plumxOrientation' => $s('horizontal or vertical.'),
                'plumxWidth' => $s('Width, e.g. 300px or 100%.'), 'plumxHideWhenEmpty' => $b('Hide PlumX without data.'), 'plumxHidePrint' => $b('Hide PlumX print.'), 'plumxBorder' => $b('PlumX border.'),
                'dimensionsStyle' => $s('small_circle, small_rectangle, large_rectangle or bar.'), 'dimensionsHideZero' => $b('Hide Dimensions at zero.'),
                'altmetricBadgeType' => $s('donut, medium-donut or bar.'), 'altmetricPopover' => $s('right, left, top or bottom.'),
            ]],
            'backendMenuLink' => ['category' => 'generic', 'settings' => ['label' => $o('Link label, locale => text.'), 'target' => $s('Internal path or external URL.'), 'icon' => $s('Icon name.')]],
            'coauthorAlert' => ['category' => 'generic', 'settings' => [
                'contributorsAlertTitle' => $o('locale => text.'), 'contributorsAlertText' => $o('locale => HTML.'), 'reviewAlertTitle' => $o('locale => text.'), 'reviewAlertText' => $o('locale => HTML.'),
                'soloWarning' => $o('locale => text.'), 'soloOk' => $o('locale => text.'), 'confirmLabel' => $o('locale => HTML.'), 'confirmError' => $o('locale => text.'),
                'requireConfirmation' => $b('Require the acknowledgement before submitting.'), 'onlyWhenSingleAuthor' => $b('Warn only single-author submissions.'),
            ]],
            'crossmarkBadge' => ['category' => 'generic', 'settings' => [
                'updatePolicyDoi' => $s('DOI of the journal\'s Crossmark update policy.'), 'showPolicyLink' => $b('Link to the policy.'),
                'position' => $s('Where the badge goes on the article page.'), 'badgeMode' => $s('widget or image.'), 'badgeWidth' => $i('Badge width in pixels.'),
            ]],
            'homeHtmlBlocks' => ['category' => 'generic', 'settings' => [
                'blockFullwidthBefore' => $o('HTML before the full-width area, locale => HTML.'), 'blockFullwidthAfter' => $o('locale => HTML.'),
                'blockIssueBefore' => $o('HTML before the current issue, locale => HTML.'), 'blockIssueAfter' => $o('locale => HTML.'), 'blockPageBottom' => $o('Bottom of the home page, locale => HTML.'),
            ]],
            'keywordCloudClassicBeautiful' => ['category' => 'blocks', 'settings' => [
                'numKeywords' => $i('How many keywords (5-120).'), 'minFont' => $i('Smallest font size.'), 'maxFont' => $i('Largest font size.'),
                'size' => $s('small, medium or large.'), 'heightPx' => $i('Height in pixels (0: automatic).'), 'rotation' => $s('horizontal, orthogonal or diagonal.'),
                'palette' => $s('soft, vibrant or mono.'), 'font' => $s('serif, sans or rounded.'), 'sampleWhenEmpty' => $b('Show sample words when there are none.'),
            ]],
            'ojsbrFilenameRename' => ['category' => 'generic', 'settings' => ['numbersOnly' => $b('Names made of numbers only.'), 'filenameLocale' => $s('Language of the names: user or context.')]],
            'ojsbrTestBanner' => ['category' => 'generic', 'settings' => ['message' => $s('JSON locale => text of the red test band (site-wide plugin).')]],
            'orcidManualEntry' => ['category' => 'generic', 'settings' => [
                'showOnRegistration' => $b('ORCID field on registration.'), 'requireOnRegistration' => $b('Required on registration.'),
                'requireOnContributor' => $b('Required for contributors.'), 'requireOnSubmit' => $b('Required to submit.'), 'editorsExempt' => $b('Managers and section editors exempt.'),
            ]],
            'orcidStatusHide' => ['category' => 'generic', 'settings' => ['hideStatusText' => $b('Hide the ORCID status text.'), 'iconMode' => $s('standard, hide or keep.')]],
            'quickSubmitAuthorDefaults' => ['category' => 'generic', 'settings' => [
                'fillEmail' => $b('Prefill the email.'), 'fillCountry' => $b('Prefill the country.'), 'fillUserGroup' => $b('Prefill the role.'),
                'email' => $s('Email to use (empty: the journal\'s support email).'), 'userGroupId' => $i('Role (0: automatic).'),
            ]],
            'requiredAuthorMetadata' => ['category' => 'generic', 'settings' => [
                'requireFamilyName' => $b('Every contributor needs a family name.'), 'requireAffiliation' => $b('... an affiliation.'), 'requireBiography' => $b('... a biography.'),
                'requireOnSubmit' => $b('Block submitting while missing.'), 'editorsExempt' => $b('Managers and section editors exempt.'),
            ]],
            'requiredMultilingualMetadata' => ['category' => 'generic', 'settings' => [
                'titleLocales' => $o('Languages the title is required in (list of locale codes).'), 'abstractLocales' => $o('Languages of the abstract.'), 'keywordsLocales' => $o('Languages of the keywords.'),
            ]],
            'staticEditorialTeam' => ['category' => 'generic', 'settings' => [
                'mode' => $s('staticOnly, staticFirst or staticLast.'), 'showReviewers' => $b('Also list reviewers.'), 'showHistoryLink' => $b('Link to the history.'),
                'hideOnHistoryPage' => $b('Hide on the history page.'), 'relabelField' => $b('Relabel the masthead field.'),
            ]],
            'visitorMap' => ['category' => 'blocks', 'settings' => [
                'days' => $i('Period in days.'), 'startDate' => $s('Fixed start date YYYY-MM-DD.'), 'metric' => $s('unique or total.'), 'showSummary' => $b('Show the summary.'),
                'topCount' => $i('Countries listed (max 20).'), 'excludedCountries' => $s('Comma-separated ISO codes left out.'),
                'colorLand' => $color('Land colour'), 'colorHighlight' => $color('Highlight colour'), 'antiScraper' => $b('Filter scrapers.'), 'blockTitle' => $s('JSON locale => title.'),
            ]],
            'whatsAppContributor' => ['category' => 'generic', 'settings' => []],
            'recommendByAuthor' => ['category' => 'generic', 'settings' => [
                'recommendationCount' => $i('Articles shown.'), 'maxRecommendations' => $i('Articles stored.'), 'orderBy' => $s('metric or date.'),
                'matchByOrcid' => $i('1: also match by ORCID.'), 'maxAgeDays' => $i('Recompute after days.'), 'computeOnDemand' => $i('1: compute on the article page when missing.'),
            ]],
            'recommendBySimilarity' => ['category' => 'generic', 'settings' => [
                'recommendationCount' => $i('Articles shown.'), 'maxRecommendations' => $i('Articles stored.'), 'maxAgeDays' => $i('Recompute after days.'), 'computeOnDemand' => $i('1: compute on the article page when missing.'),
            ]],
            'ojsbrAmplitude' => ['category' => 'themes', 'settings' => array_merge(
                array_map($color, array_combine($k = ['headerBg', 'headerText', 'navBg', 'navText', 'highlightColor', 'pageBg', 'cardBg', 'textColor', 'headingColor', 'linkColor', 'primaryColor', 'secondaryColor', 'accentColor', 'footerBg'], $k)),
                ['bannerHeight' => $s('Banner height option.'), 'contentWidth' => $s('Content width option.'), 'cornerStyle' => $s('square, soft, rounded or round.'), 'effects' => $s('Effects option.'),
                 'stickyNav' => $s('Sticky menu (switch).'), 'coverZoom' => $s('Zoom covers (switch).'), 'articleColumns' => $s('Article columns (switch).'), 'sectionBands' => $s('Section bands (switch).'), 'footerIdentity' => $s('Footer identity (switch).')]
            )],
            'ojsbr' => ['category' => 'themes', 'settings' => array_merge(
                array_map($color, array_combine($k = ['baseColour', 'menuLink', 'menuHover', 'menuHoverBg', 'siteNameBg', 'hamburgerColor', 'cookieBg', 'userBarBg', 'userMenuColor', 'footerBg', 'footerBar', 'bodyBg', 'dividerColor'], $k)),
                ['dividerWidth' => $s('Divider width, e.g. 4px.'), 'userTopbar' => $s('User top bar option.')]
            )],
        ];
    }
}
