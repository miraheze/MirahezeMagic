<?php

namespace Miraheze\MirahezeMagic\Maintenance\Base;

use MediaWiki\MainConfigNames;
use MediaWiki\Maintenance\Maintenance;
use Wikimedia\StringUtils\StringUtils;
use function array_filter;
use function array_intersect;
use function array_slice;
use function array_values;
use function file;
use function preg_match;
use const FILE_IGNORE_NEW_LINES;
use const FILE_SKIP_EMPTY_LINES;

abstract class WikiSelectionMaintenance extends Maintenance {

	public function __construct() {
		parent::__construct();

		$this->addOption( 'file', 'Path to a file with the database names to use, one per line.', false, true );
		$this->addOption( 'regex', 'Only select wikis whose database name matches this regular expression.', false, true );
		$this->addOption( 'all-wikis', 'Select all wikis.' );

		$this->addOption( 'active', 'Only select active wikis.' );
		$this->addOption( 'closed', 'Only select closed wikis.' );
		$this->addOption( 'deleted', 'Only select deleted wikis.' );
		$this->addOption( 'inactive', 'Only select inactive wikis.' );

		$this->addOption( 'limit', 'Select at most this many wikis.', false, true );
	}

	protected function getSelectedWikis(): array {
		if ( $this->hasOption( 'regex' ) && !StringUtils::isValidPCRERegex( $this->getOption( 'regex' ) ) ) {
			$this->fatalError( 'Invalid regular expression: ' . $this->getOption( 'regex' ) );
		}

		if ( $this->hasOption( 'file' ) ) {
			$dbnames = file( $this->getOption( 'file' ), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
			if ( !$dbnames ) {
				$this->fatalError( 'Unable to read file, exiting' );
			}
		} elseif ( $this->hasOption( 'all-wikis' ) || $this->hasStateFilter() ) {
			$dbnames = $this->getConfig()->get( MainConfigNames::LocalDatabases );
		} else {
			$dbnames = [ $this->getConfig()->get( MainConfigNames::DBname ) ];
		}

		if ( $this->hasOption( 'regex' ) ) {
			$pattern = $this->getOption( 'regex' );
			$dbnames = array_filter(
				$dbnames,
				static fn ( string $dbname ): bool => preg_match( $pattern, $dbname ) === 1
			);
		}

		if ( $this->hasStateFilter() ) {
			$dbnames = array_intersect( $dbnames, $this->getWikisMatchingStateFilter() );
		}

		$limit = $this->getOption( 'limit' );
		if ( $limit !== null ) {
			$dbnames = array_slice( $dbnames, 0, (int)$limit );
		}

		return array_values( $dbnames );
	}

	private function hasStateFilter(): bool {
		return $this->hasOption( 'active' ) ||
			$this->hasOption( 'closed' ) ||
			$this->hasOption( 'deleted' ) ||
			$this->hasOption( 'inactive' );
	}

	private function getWikisMatchingStateFilter(): array {
		$dbr = $this->getServiceContainer()->get( 'CreateWikiDatabaseUtils' )->getGlobalReplicaDB();

		$conds = [];
		if ( $this->hasOption( 'active' ) ) {
			$conds[] = $dbr->expr( 'wiki_closed', '=', 0 );
			$conds[] = $dbr->expr( 'wiki_deleted', '=', 0 );
			$conds[] = $dbr->expr( 'wiki_inactive', '=', 0 );
		}

		if ( $this->hasOption( 'closed' ) ) {
			$conds[] = $dbr->expr( 'wiki_closed', '=', 1 );
		}

		if ( $this->hasOption( 'deleted' ) ) {
			$conds[] = $dbr->expr( 'wiki_deleted', '=', 1 );
		}

		if ( $this->hasOption( 'inactive' ) ) {
			$conds[] = $dbr->expr( 'wiki_inactive', '=', 1 );
		}

		return $dbr->newSelectQueryBuilder()
			->select( 'wiki_dbname' )
			->from( 'cw_wikis' )
			->where( $conds )
			->caller( __METHOD__ )
			->fetchFieldValues();
	}
}
