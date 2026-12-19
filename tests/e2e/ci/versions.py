#!/usr/bin/env python3
"""
The WordPress versions the browser tests run on in CI, from WordPress.org's
update offers (.github/workflows/ci.yml):

  rc       The release candidate, while there is one (not a beta).
  current  The latest release.
  prior    The latest release of the branch before it (7.1.x for 7.2).
  floor    The latest release of the major version before (6.9.x for 7.x):
           what README.txt's "Requires at least" names.

Prints a JSON list of {"role": ..., "version": ...}. If WordPress.org cannot
be reached, only the latest release, as "latest", so the tests still run.

Adapted from the PhotoPress plugin's tests/e2e/ci/versions.py.
"""
import json
import re
import sys
import urllib.request

API = 'https://api.wordpress.org/core/version-check/1.7/?channel=beta'


def branch( version ):
	"""(7, 1) for 7.1.5 or 7.1-RC4."""
	return tuple( int( part ) for part in version.split( '-' )[ 0 ].split( '.' )[ :2 ] )


def versions( offers ):
	development = next( ( o[ 'version' ] for o in offers if o.get( 'response' ) == 'development' ), None )
	current = next( o[ 'version' ] for o in offers if o.get( 'response' ) == 'upgrade' )
	releases = sorted( { o[ 'version' ] for o in offers if '-' not in o[ 'version' ] }, key=lambda v: tuple( int( p ) for p in v.split( '.' ) ), reverse=True )
	prior = next( ( v for v in releases if branch( v ) < branch( current ) ), None )
	floor = next( ( v for v in releases if branch( v )[ 0 ] < branch( current )[ 0 ] ), None )

	matrix = []
	if development and re.search( r'-RC\d+$', development, re.I ) and branch( development ) > branch( current ):
		matrix.append( { 'role': 'rc', 'version': development } )
	matrix.append( { 'role': 'current', 'version': current } )
	if prior:
		matrix.append( { 'role': 'prior', 'version': prior } )
	if floor and floor != prior:
		matrix.append( { 'role': 'floor', 'version': floor } )
	return matrix


def main():
	try:
		with urllib.request.urlopen( API, timeout=30 ) as response:
			matrix = versions( json.load( response )[ 'offers' ] )
	except Exception as error:  # noqa: BLE001 -- any failure falls back to the latest release.
		print( f'WordPress.org versions not read ({ error }); testing the latest release only.', file=sys.stderr )
		matrix = [ { 'role': 'current', 'version': 'latest' } ]
	print( json.dumps( matrix ) )


if __name__ == '__main__':
	main()
