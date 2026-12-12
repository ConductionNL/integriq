/**
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

// The rules of @nextcloud/stylelint-config 3.2.2, carried here because that
// package peers stylelint ^17 and its 'stylelint-config-recommended-vue/scss'
// entry does not load under stylelint 18. Switch back to extending it once a
// release peers stylelint 18. Not carried: the `csstools/use-logical` warning
// (stylelint-use-logical has no release that accepts stylelint 18.x).

const additionalPseudoSelectors = [
	// Vue <style scoped>
	'deep',
	'slotted',
	'v-deep',
	// CSS Modules (including Vue <style module>)
	'global',
	'local',
]

module.exports = {
	extends: [
		'stylelint-config-recommended-scss',
		'stylelint-config-recommended-vue/scss',
	],
	ignoreFiles: ['**/*.js', '**/*.ts', '**/*.svg'],
	rules: {
		// Stylistic rules conflicting with prettier
		'scss/operator-no-newline-after': null,
		'scss/operator-no-newline-before': null,

		'selector-type-no-unknown': null,
		'rule-empty-line-before': [
			'always',
			{
				ignore: ['after-comment', 'inside-block'],
			},
		],
		'declaration-empty-line-before': [
			'never',
			{
				ignore: ['after-declaration'],
			},
		],
		'comment-empty-line-before': null,
		'selector-type-case': null,
		'no-descending-specificity': null,
		'selector-pseudo-class-no-unknown': [
			true,
			{
				ignorePseudoClasses: additionalPseudoSelectors,
			},
		],
		'selector-pseudo-element-no-unknown': [
			true,
			{
				ignorePseudoElements: additionalPseudoSelectors,
			},
		],
		'no-invalid-position-declaration': null,

		// Consistent with ES imports
		'scss/load-partial-extension': 'always',
	},
	overrides: [
		{
			files: ['*.scss', '**/*.scss'],
			rules: {
				'at-rule-no-unknown': null,
				'scss/at-rule-no-unknown': true,
			},
		},
	],
}
