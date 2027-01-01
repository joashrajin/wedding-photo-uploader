const path = require( 'path' );

const quote = ( file ) =>
	JSON.stringify( path.relative( process.cwd(), file ) );

module.exports = {
	'*.php': ( files ) => {
		const targets = files
			.map( ( file ) => path.relative( process.cwd(), file ) )
			.filter( ( file ) => ! /^blocks\/[^/]+\/build\//.test( file ) );

		if ( targets.length === 0 ) {
			return [];
		}

		const args = targets
			.map( ( file ) => JSON.stringify( file ) )
			.join( ' ' );
		return `sh -c 'if [ ! -x vendor/bin/phpcs ]; then echo "Error: vendor/bin/phpcs is missing. Run \\"composer install\\" first." >&2; exit 1; fi; vendor/bin/phpcs ${ args }'`;
	},
	'*.{css,scss}': ( files ) => {
		const targets = files
			.map( ( file ) => path.relative( process.cwd(), file ) )
			.filter(
				( file ) =>
					file !== 'assets/css/simple-lightbox.min.css' &&
					! /^blocks\/[^/]+\/build\//.test( file )
			);

		if ( targets.length === 0 ) {
			return [];
		}

		return `npx wp-scripts lint-style ${ targets
			.map( ( file ) => JSON.stringify( file ) )
			.join( ' ' ) }`;
	},
	// Note: wp-scripts lint-js can be added here once the package.json overrides crash is resolved.
	'*.{js,json}': ( files ) => {
		const targets = files
			.map( ( file ) => path.relative( process.cwd(), file ) )
			.filter(
				( file ) =>
					file !== 'assets/js/simple-lightbox.min.js' &&
					file !== 'package-lock.json' &&
					! /^blocks\/[^/]+\/build\//.test( file )
			);

		if ( targets.length === 0 ) {
			return [];
		}

		return `npx prettier --check ${ targets
			.map( ( file ) => JSON.stringify( file ) )
			.join( ' ' ) }`;
	},
	'*.md': ( files ) =>
		`npx wp-scripts lint-md-docs ${ files.map( quote ).join( ' ' ) }`,
	'package.json': () => 'npx wp-scripts lint-pkg-json',
};
