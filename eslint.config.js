'use strict';

const { defineConfig, globalIgnores } = require( 'eslint/config' );
const wikimedia = require( 'eslint-config-wikimedia/flat' );

module.exports = defineConfig( [
	globalIgnores( [
		// Build
		'vendor/',

		// Language files written automatically by TranslateWiki
		'**/i18n/**/*.json',
		'!**/i18n/**/en.json',
		'!**/i18n/**/qqq.json'
	] ),

	{
		extends: [ wikimedia( 'client', 'jquery', 'mediawiki' ) ],
		languageOptions: {
			globals: {
				ve: 'writable',
				VisualEditorSupportCheck: 'readonly',
				unicodeJS: 'readonly',
				RangeFix: 'readonly',
				Papa: 'readonly'
			}
		},
		rules: {
			'no-jquery/no-hide': 'error',
			'no-jquery/no-show': 'error',
			'no-jquery/no-toggle': 'error',
			'max-len': 'off',
			'es-x/no-async-functions': 'warn',
			'es-x/no-block-scoped-variables': 'warn',
			'es-x/no-destructuring': 'warn'
		}
	},

	{
		files: [ 'eslint.config.js' ],
		rules: {
			'es-x/no-block-scoped-variables': 'off',
			'es-x/no-destructuring': 'off'
		}
	},

	// API tests
	{
		files: [ 'tests/api-testing/**' ],
		extends: [ wikimedia( 'server', 'node', 'language/es2017', 'mocha' ) ],
		languageOptions: {
			ecmaVersion: 2018
		},
		rules: {
			camelcase: 'off',
			'es-x/no-arrow-functions': 'warn',
			'prefer-arrow-callback': 'warn',
			'space-before-function-paren': 'warn'
		}
	}
] );
