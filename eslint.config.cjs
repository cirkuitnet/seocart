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
		// WordPress's own packages: the browser source imports them, WordPress provides them at run
		// time, and none is installed or listed as a package. The storefront's script modules may
		// import only the module packages (`@wordpress/interactivity`, `@wordpress/interactivity-router`,
		// `@wordpress/a11y`; the build rejects any other `@wordpress/*` import in a module). A pattern,
		// not a list, so a new import needs no entry here and no disable. `import/internal-regex` makes
		// the extraneous-dependencies rule skip them (it reports only external packages); `ignore` makes
		// the unresolved rule skip them. The Jest tests under `assets/**/test/` fall under the same
		// `files` glob; the Node tools and the E2E tests keep both rules, as what they import from
		// `@wordpress/*` is installed.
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
