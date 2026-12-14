/**
 * Compare `Tested up to` in readme.txt with the current WordPress release.
 *
 *   bun tools/wp-tested.ts                   fail when the readme is behind
 *   bun tools/wp-tested.ts --fix             set it to the current major.minor
 *   bun tools/wp-tested.ts --readme <path>   check another readme.txt
 *
 * Run it for every release (`bun run check:wp-tested`). svn-deploy.yml runs it
 * on the built ZIP before it ships a stable version. It also fails when
 * api.wordpress.org can't be reached: an unknown version isn't a pass.
 */

import { readFileSync, writeFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { parseArgs } from 'node:util';

const API = 'https://api.wordpress.org/core/version-check/1.7/';
const TESTED = /^(Tested up to:[ \t]*)(\S+)[ \t]*$/im;

/** `7.2.1` → `7.2`; null when it isn't a version. */
export function majorMinor( version: string ): string | null {
	return version.match( /^(\d+\.\d+)(?:\.\d+)?$/ )?.[ 1 ] ?? null;
}

/** `Tested up to` in the readme's header block (it ends at the first blank line) as major.minor; null when missing or malformed. */
export function testedUpTo( readme: string ): string | null {
	return majorMinor( readme.split( /\n\s*\n/ )[ 0 ].match( TESTED )?.[ 2 ] ?? '' );
}

export function isBehind( tested: string, current: string ): boolean {
	const [ major, minor ] = tested.split( '.' ).map( Number );
	const [ currentMajor, currentMinor ] = current.split( '.' ).map( Number );
	return major < currentMajor || ( major === currentMajor && minor < currentMinor );
}

export function setTested( readme: string, version: string ): string {
	return readme.replace( TESTED, ( _, label ) => label + version );
}

async function currentWordPress(): Promise< string > {
	const response = await fetch( API, { signal: AbortSignal.timeout( 15_000 ) } );
	if ( ! response.ok ) {
		throw new Error( `HTTP ${ response.status }` );
	}
	const data = ( await response.json() ) as { offers?: { current?: string }[] };
	const version = majorMinor( data.offers?.[ 0 ]?.current ?? '' );
	if ( ! version ) {
		throw new Error( 'no version in the response' );
	}
	return version;
}

/** Returns the exit code. */
export async function run( args: string[] ): Promise< number > {
	const { values } = parseArgs( { args, options: { fix: { type: 'boolean' }, readme: { type: 'string' } } } );
	const file = values.readme ?? resolve( import.meta.dir, '..', 'readme.txt' );

	let current: string;
	try {
		current = await currentWordPress();
	} catch ( error ) {
		console.error( `✗ Couldn't get the current WordPress version from ${ API } (${ ( error as Error ).message }), so "Tested up to" is unchecked. Try again.` );
		return 1;
	}

	// Read after the request, so --fix can't write back an old copy.
	const readme = readFileSync( file, 'utf8' );
	const tested = testedUpTo( readme );
	if ( ! tested ) {
		console.error( `✗ No valid "Tested up to:" line in the header of ${ file }.` );
		return 1;
	}
	if ( ! isBehind( tested, current ) ) {
		console.log( `✓ Tested up to: ${ tested } (current WordPress: ${ current }).` );
		return 0;
	}
	if ( values.fix ) {
		writeFileSync( file, setTested( readme, current ) );
		console.log( `✓ Tested up to: ${ tested } → ${ current }. Confirm the plugin runs on WordPress ${ current } before you ship it.` );
		return 0;
	}
	console.error( `✗ readme.txt says "Tested up to: ${ tested }", but WordPress ${ current } is out. Confirm the plugin runs on it, then run \`bun run check:wp-tested --fix\`.` );
	return 1;
}

if ( import.meta.main ) {
	process.exit( await run( process.argv.slice( 2 ) ) );
}
