<?php

namespace Miraheze\MirahezeMagic\Maintenance;

/**
 * Upgrade wikis in bulk to minimize server load spikes when invalidating CreateWiki cache.
 *
 * See https://meta.miraheze.org/wiki/Tech:Upgrading_MediaWiki
 */

use MediaWiki\Shell\Shell;
use Miraheze\MirahezeMagic\Maintenance\Base\WikiSelectionMaintenance;
use MirahezeFunctions;
use function array_chunk;
use function array_filter;
use function count;
use function file_get_contents;
use function is_dir;
use function is_string;
use function json_decode;
use function sleep;
use function str_starts_with;
use const MW_VERSION;

class BatchUpgradeWikis extends WikiSelectionMaintenance {

	public function __construct() {
		parent::__construct();

		$this->addDescription(
			'Upgrade a list of wikis in batches.'
		);

		$this->addOption( 'json', 'Path to the UpgradeWiki JSON file.', true, true );
		$this->addOption( 'wikis-per-batch', 'Number of wikis per batch (default: 50).', false, true );
		$this->addOption( 'sleep', 'Seconds to wait between batches (default: 5).', false, true );
		$this->addOption( 'force', 'Also run UpgradeWiki on wikis already on the target version.' );

		$this->requireExtension( 'MirahezeMagic' );
	}

	public function execute() {
		$jsonPath = $this->getOption( 'json' );
		$mwversion = json_decode( (string)file_get_contents( $jsonPath ), true )['mwversion'] ?? null;
		if ( !is_string( $mwversion ) || $mwversion === '' ) {
			$this->fatalError( "Unable to read 'mwversion' from $jsonPath" );
		}

		if ( !is_dir( "/srv/mediawiki/$mwversion" ) ) {
			$this->fatalError( "/srv/mediawiki/$mwversion does not exist" );
		}

		$runningVersion = MW_VERSION;
		if ( !str_starts_with( $runningVersion, $mwversion ) ) {
			$this->fatalError(
				"This script is running under MediaWiki $runningVersion, but the JSON targets $mwversion. "
				. 'Make sure to run this script on the target version.'
			);
		}

		$dbnames = $this->getSelectedWikis();
		if ( !$this->hasOption( 'force' ) ) {
			$dbnames = array_filter(
				$dbnames,
				static fn ( string $dbname ): bool => MirahezeFunctions::getMediaWikiVersion( $dbname ) !== $mwversion
			);
		}

		$batches = array_chunk( $dbnames, (int)$this->getOption( 'wikis-per-batch', 50 ) );
		$sleep = (int)$this->getOption( 'sleep', 5 );

		$this->output(
			'Found ' . count( $dbnames ) . " wikis to upgrade to $mwversion, in " . count( $batches ) . " batches.\n"
		);

		foreach ( $batches as $i => $batch ) {
			$this->output( '=== Batch ' . ( $i + 1 ) . '/' . count( $batches ) . " ===\n" );

			// Change the version first so that no old code writes to the old
			// database after UpgradeWiki populates the new table
			$this->changeVersion( $batch, $mwversion );

			foreach ( $batch as $dbname ) {
				$this->output( "==> Running UpgradeWiki on $dbname\n" );
				if ( !$this->runUpgradeWiki( $dbname, $jsonPath ) ) {
					$this->output( "UpgradeWiki failed on $dbname.\n" );
				}
			}

			if ( $sleep > 0 && $i < count( $batches ) - 1 ) {
				$this->output( "Sleeping for $sleep seconds...\n" );
				sleep( $sleep );
			}
		}
	}

	private function runUpgradeWiki( string $dbname, string $jsonPath ): bool {
		$result = Shell::makeScriptCommand(
			'MirahezeMagic:UpgradeWiki',
			[ '--wiki', $dbname, '--json', $jsonPath ]
		)
			->limits( [ 'time' => 0, 'walltime' => 0, 'memory' => 0, 'filesize' => 0 ] )
			->forwardStderr()
			->execute();

		$this->output( $result->getStdout() );
		return $result->getExitCode() === 0;
	}

	private function changeVersion( array $dbnames, string $mwversion ): void {
		$services = $this->getServiceContainer();
		$remoteWikiFactory = $services->get( 'RemoteWikiFactory' );

		$this->beginTransactionRound( __METHOD__ );
		foreach ( $dbnames as $dbname ) {
			$remoteWiki = $remoteWikiFactory->newInstance( $dbname );
			$remoteWiki->disableResetDatabaseLists();
			$oldVersion = MirahezeFunctions::getMediaWikiVersion( $dbname );
			$remoteWiki->setExtraFieldData( 'mediawiki-version', $mwversion, default: $oldVersion );
			$remoteWiki->commit();
			$this->output( "Upgraded $dbname from $oldVersion to $mwversion\n" );
		}
		$this->commitTransactionRound( __METHOD__ );

		$services->get( 'CreateWikiDataStore' )->resetDatabaseLists( isNewChanges: true );
	}
}

// @codeCoverageIgnoreStart
return BatchUpgradeWikis::class;
// @codeCoverageIgnoreEnd
