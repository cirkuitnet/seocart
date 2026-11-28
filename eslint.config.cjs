/**
 * ESLint flat config: the @wordpress/scripts defaults plus this repository's ignores.
 *
 * The default config ignores only build/, node_modules/ and vendor/. Everything else
 * that is generated or third-party is listed here, so `npm run lint:js` lints first-party
 * source only.
 */
const defaultConfig = require( '@wordpress/scripts/config/eslint.config.cjs' );

module.exports = [
	{
		ignores: [
			'**/vendor-scoped/**',
			'**/dist/**',
			'**/artifacts/**',
			'**/test-results/**',
			'**/playwright-report/**',
		],
	},
	...defaultConfig,
	{
		// WordPress's own scripts: the build leaves every `@wordpress/*` import in the browser source
		// out and lists it in the .asset.json file, and WordPress loads it before ours, so none is
		// installed or listed as a package. A pattern, not a list, so a new import needs no entry here
		// and no disable. `import/internal-regex` makes the extraneous-dependencies rule skip them
		// (it reports only external packages); `ignore` makes the unresolved rule skip them. The
		// Node tools and the tests keep both rules: what they import from `@wordpress/*` is installed.
		files: [ 'assets/**/*.{js,jsx,ts,tsx}' ],
		settings: {
			'import/internal-regex': '^@wordpress/',
		},
		rules: {
			'import/no-unresolved': [ 'error', { ignore: [ '^@wordpress/' ] } ],
		},
	},
	{
		// Command-line tools run under Node, not in a browser, and report to the console.
		files: [ 'bin/**/*.js', '*.config.{js,cjs,mjs}' ],
		languageOptions: {
			globals: {
				__dirname: 'readonly',
				module: 'writable',
				process: 'readonly',
				require: 'readonly',
			},
		},
		rules: {
			'no-console': 'off',
		},
	},
	{
		// The package's own `test` works on a trusted certificate and fails on a development one.
		files: [ 'tests/E2E/specs/**/*.ts' ],
		rules: {
			'no-restricted-imports': [
				'error',
				{
					paths: [
						{
							name: '@wordpress/e2e-test-utils-playwright',
							message:
								'Import test and expect from ../fixtures: the package fixture ignores SEOCART_E2E_IGNORE_HTTPS_ERRORS and keeps its own session file.',
						},
					],
				},
			],
		},
	},
];
