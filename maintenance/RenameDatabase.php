<?php

namespace Miraheze\MirahezeMagic\Maintenance;

/**
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along
 * with this program; if not, write to the Free Software Foundation, Inc.,
 * 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301, USA.
 * http://www.gnu.org/copyleft/gpl.html
 *
 * @file
 * @ingroup Maintenance
 * @author Universal Omega
 * @version 2.0
 */

use MediaWiki\Maintenance\Maintenance;
use Miraheze\CreateWiki\ConfigNames;
use Miraheze\CreateWiki\Exceptions\MissingWikiError;
use Miraheze\CreateWiki\Redirects\RedirectType;
use Miraheze\CreateWiki\Services\RedirectManager;
use RuntimeException;
use stdClass;
use Throwable;
use Wikimedia\Rdbms\DBConnRef;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\Rdbms\ILoadBalancer;

class RenameDatabase extends Maintenance {

	/** @var array<string, string[]> The tables that were moved for each old database. */
	private array $tablesMoved = [];
	private bool $hasCargoDB = false;
	private bool $wikiRenameStarted = false;
	private ?int $redirectDays = null;
	private string $performer = '';
	private string $redirectDomain = '';
	private ?stdClass $replacedRedirect = null;

	public function __construct() {
		parent::__construct();

		$this->addDescription( 'Rename a database by creating a new one and moving all tables from the old one.' );
		$this->addOption( 'rename', 'Specify to actually perform the rename. Otherwise just performs a dry run.' );
		$this->addOption( 'old', 'The name of the old database to rename.', true, true );
		$this->addOption( 'new', 'The new name for the database.', true, true );

		$this->addOption( 'user',
			'Username of the person running this script. ' .
			'Will be used in the log and notification.',
		true, true );

		$this->addOption( 'redirect-days',
			'How many days the old name redirects to the new one. ' .
			'Defaults to $wgCreateWikiRenameRedirectDays.',
		false, true );
		$this->addOption( 'no-redirect', 'Do not leave a redirect from the old name.' );

		$this->requireExtension( 'CreateWiki' );
	}

	public function execute(): void {
		[ $oldDatabaseName, $newDatabaseName, $dryRun ] = $this->parseAndValidateOptions();
		$this->performer = $this->getPerformer();
		$this->validateSuffixAndAlnum( $oldDatabaseName, $newDatabaseName );
		$this->validateRedirects( $oldDatabaseName, $newDatabaseName );

		if ( $dryRun ) {
			$this->output( "Dry run mode enabled. No changes will be made. Use --rename to actually perform the rename.\n" );
		}

		if ( !$dryRun ) {
			$this->output( "Renaming database: $oldDatabaseName to $newDatabaseName. If this is wrong, Ctrl-C now!\n" );
			$this->countDown( 10 );
		}

		[ $cluster, $dbw ] = $this->getClusterAndDbw( $oldDatabaseName );
		$this->verifyDatabaseExistence( $dbw, $oldDatabaseName, $newDatabaseName, $cluster );

		// The old and new names of every database to move. Cargo always uses the
		// name of the wiki database so it has to be renamed together with it.
		$databases = [ $oldDatabaseName => $newDatabaseName ];
		$collations = [ $oldDatabaseName => $this->getConfig()->get( ConfigNames::Collation ) ];
		if ( $this->hasCargoDB ) {
			$databases["{$oldDatabaseName}cargo"] = "{$newDatabaseName}cargo";
			$collations["{$oldDatabaseName}cargo"] = $this->getDatabaseCollation( $dbw, "{$oldDatabaseName}cargo" );
		}

		try {
			foreach ( $databases as $old => $new ) {
				$this->createNewDatabase( $dbw, $new, $collations[$old], $dryRun );
				$this->moveTables( $dbw, $old, $new, $dryRun );
			}

			if ( !$dryRun ) {
				$this->performWikiRename(
					$oldDatabaseName, $newDatabaseName, $this->redirectDays, $this->performer
				);
				$this->sendNotification( $oldDatabaseName, $newDatabaseName );
			}
		} catch ( Throwable $t ) {
			$errorMessage = $t->getMessage();
			$this->output( "Error occurred: $errorMessage\nAttempting rollback...\n" );
			$this->rollbackTables( $dbw, $databases, $errorMessage, $dryRun );
			if ( $this->wikiRenameStarted ) {
				$this->rollbackWikiRename( $oldDatabaseName, $newDatabaseName );
			}
			$this->fatalError( "Error during rename: $errorMessage" );
		}

		if ( $dryRun ) {
			foreach ( $databases as $old => $_ ) {
				$this->output( "DRY RUN: Would drop $old if it is empty after moving all tables.\n" );
			}

			$this->output( "DRY RUN: Database rename simulation complete on cluster $cluster.\n" );
			return;
		}

		// Rolling back needs the old databases so only drop them once everything else worked.
		foreach ( $databases as $old => $_ ) {
			$this->dropDatabaseIfEmpty( $dbw, $old );
		}

		$this->output( "Database renamed successfully on cluster $cluster.\n" );
	}

	private function getPerformer(): string {
		$databaseUtils = $this->getServiceContainer()->get( 'CreateWikiDatabaseUtils' );

		// The log is on the central wiki and needs the ID the user has there.
		if ( !$databaseUtils->isCurrentWikiCentral() ) {
			$this->fatalError( 'This script has to be run on ' . $databaseUtils->getCentralWikiID() . '.' );
		}

		$name = $this->getOption( 'user', '' );
		$user = $this->getServiceContainer()->getUserFactory()->newFromName( $name );
		if ( !$user || !$user->isRegistered() ) {
			$this->fatalError( "--user has to be an existing account but '$name' is not." );
		}

		return $user->getName();
	}

	private function parseAndValidateOptions(): array {
		$oldDatabaseName = strtolower( $this->getOption( 'old' ) );
		$newDatabaseName = strtolower( $this->getOption( 'new' ) );
		$dryRun = !$this->hasOption( 'rename' );

		if ( !$oldDatabaseName || !$newDatabaseName ) {
			$this->fatalError( 'Both old and new database names are required.' );
		}

		$redirectDays = $this->hasOption( 'no-redirect' ) ? '0' : $this->getOption( 'redirect-days' );
		if ( $redirectDays !== null && !ctype_digit( $redirectDays ) ) {
			$this->fatalError( '--redirect-days must be a whole number.' );
		}

		$this->redirectDays = $redirectDays === null ? null : (int)$redirectDays;

		return [ $oldDatabaseName, $newDatabaseName, $dryRun ];
	}

	private function validateSuffixAndAlnum(
		string $oldDatabaseName,
		string $newDatabaseName
	): void {
		$suffix = $this->getConfig()->get( ConfigNames::DatabaseSuffix );
		if ( !str_ends_with( $oldDatabaseName, $suffix ) || !str_ends_with( $newDatabaseName, $suffix ) ) {
			$this->fatalError( "ERROR: Cannot rename $oldDatabaseName to $newDatabaseName because it ends in an invalid suffix." );
		}

		$validator = $this->getServiceContainer()->get( 'CreateWikiValidator' );
		if ( !$validator->isValidDatabaseName( $newDatabaseName ) ) {
			$this->fatalError( "ERROR: Cannot rename $oldDatabaseName to $newDatabaseName because it contains characters other than a-z, 0-9 and single underscores." );
		}
	}

	private function validateRedirects(
		string $oldDatabaseName,
		string $newDatabaseName
	): void {
		$redirectManager = $this->getRedirectManager();
		$this->redirectDomain = $this->getPrimaryDomain( $oldDatabaseName );

		// CreateWiki checks this as well but by then all tables were already moved.
		$isReserved = $redirectManager->isReserved(
			dbname: $newDatabaseName,
			ignoreTarget: $oldDatabaseName,
			flags: IDBAccessObject::READ_LATEST
		);

		if ( $isReserved ) {
			$this->fatalError( "ERROR: Cannot rename $oldDatabaseName to $newDatabaseName because that name, or a similar one, redirects to another wiki." );
		}

		// This is gone after the rename if the wiki goes back to an old name.
		$this->replacedRedirect = $redirectManager->get( $newDatabaseName, IDBAccessObject::READ_LATEST );

		$days = $this->redirectDays ?? (int)$this->getConfig()->get( ConfigNames::RenameRedirectDays );
		if ( $days === 0 ) {
			$this->output( "$oldDatabaseName will not redirect to $newDatabaseName.\n" );
			return;
		}

		if ( !in_array( $this->redirectDomain, $redirectManager->getDomains(), true ) ) {
			$this->fatalError( "ERROR: Redirects can not use {$this->redirectDomain}, which is the primary domain of $oldDatabaseName." );
		}

		$hostname = $redirectManager->getHostname( $oldDatabaseName, $this->redirectDomain );
		$this->output( "$hostname will redirect to $newDatabaseName for $days days.\n" );
	}

	private function getPrimaryDomain( string $databaseName ): string {
		$defaultDomain = $this->getConfig()->get( ConfigNames::Subdomain );

		try {
			$remoteWiki = $this->getServiceContainer()->get( 'RemoteWikiFactory' )->newInstance( $databaseName );
		} catch ( MissingWikiError ) {
			$this->fatalError( "The wiki $databaseName does not exist." );
		}

		return $remoteWiki->getExtraFieldData( 'primary-domain', default: $defaultDomain ) ?: $defaultDomain;
	}

	private function performWikiRename(
		string $oldDatabaseName,
		string $newDatabaseName,
		?int $redirectDays,
		string $performer
	): void {
		$wikiManagerFactory = $this->getServiceContainer()->get( 'WikiManagerFactory' );
		$wikiManager = $wikiManagerFactory->newInstance( $oldDatabaseName );

		$this->wikiRenameStarted = true;
		$rename = $wikiManager->rename(
			newDatabaseName: $newDatabaseName,
			redirectDomain: $this->redirectDomain,
			redirectDays: $redirectDays,
			performer: $performer
		);

		if ( $rename ) {
			throw new RuntimeException( $rename );
		}
	}

	private function rollbackWikiRename(
		string $oldDatabaseName,
		string $newDatabaseName
	): void {
		try {
			// Without a performer this is not logged.
			$this->performWikiRename( $newDatabaseName, $oldDatabaseName, redirectDays: 0, performer: '' );

			$redirect = $this->replacedRedirect;
			if ( $redirect ) {
				$this->getRedirectManager()->add(
					source: $newDatabaseName,
					domain: $redirect->cr_domain,
					target: $oldDatabaseName,
					type: RedirectType::from( $redirect->cr_type ),
					expiry: wfTimestampOrNull( TS_ISO_8601, $redirect->cr_expiry ) ?? 'infinity',
					performer: $redirect->cr_performer,
					reason: (string)$redirect->cr_reason
				);
			}
		} catch ( Throwable $t ) {
			$this->output( "Rollback for CreateWiki rename failed: {$t->getMessage()}\n" );
		}
	}

	private function getRedirectManager(): RedirectManager {
		return $this->getServiceContainer()->get( 'CreateWikiRedirectManager' );
	}

	private function getClusterAndDbw( string $oldDatabaseName ): array {
		$databaseUtils = $this->getServiceContainer()->get( 'CreateWikiDatabaseUtils' );
		$dbr = $databaseUtils->getGlobalReplicaDB();

		$cluster = $dbr->newSelectQueryBuilder()
			->from( 'cw_wikis' )
			->field( 'wiki_dbcluster' )
			->where( [ 'wiki_dbname' => $oldDatabaseName ] )
			->caller( __METHOD__ )
			->fetchField();

		if ( !$cluster ) {
			$this->fatalError( "Cluster for $oldDatabaseName not found in cw_wikis." );
		}

		$dbLoadBalancerFactory = $this->getServiceContainer()->getDBLoadBalancerFactory();
		$loadBalancer = $dbLoadBalancerFactory->getAllMainLBs()[ $cluster ];
		$dbw = $loadBalancer->getConnection( DB_PRIMARY, [], ILoadBalancer::DOMAIN_ANY );

		return [ $cluster, $dbw ];
	}

	private function verifyDatabaseExistence(
		DBConnRef $dbw,
		string $oldDatabaseName,
		string $newDatabaseName,
		string $cluster
	): void {
		if ( !$this->databaseExists( $dbw, $oldDatabaseName ) ) {
			$this->fatalError( "Database $oldDatabaseName does not exist on cluster $cluster." );
		}

		if ( $this->databaseExists( $dbw, $newDatabaseName ) ) {
			$this->fatalError( "Database $newDatabaseName already exists on cluster $cluster." );
		}

		$this->hasCargoDB = $this->databaseExists( $dbw, "{$oldDatabaseName}cargo" );
		if ( $this->hasCargoDB && $this->databaseExists( $dbw, "{$newDatabaseName}cargo" ) ) {
			$this->fatalError( "Database {$newDatabaseName}cargo already exists on cluster $cluster." );
		}
	}

	private function databaseExists( DBConnRef $dbw, string $databaseName ): bool {
		return (bool)$dbw->newSelectQueryBuilder()
			->from( 'information_schema.SCHEMATA' )
			->field( 'SCHEMA_NAME' )
			->where( [ 'SCHEMA_NAME' => $databaseName ] )
			->caller( __METHOD__ )
			->fetchField();
	}

	/**
	 * CreateCargoDB uses the default of the server and not $wgCreateWikiCollation. Tables
	 * Cargo creates later have to match the existing ones or joining them can fail.
	 */
	private function getDatabaseCollation( DBConnRef $dbw, string $databaseName ): string {
		$row = $dbw->newSelectQueryBuilder()
			->from( 'information_schema.SCHEMATA' )
			->fields( [ 'charset' => 'DEFAULT_CHARACTER_SET_NAME', 'collation' => 'DEFAULT_COLLATION_NAME' ] )
			->where( [ 'SCHEMA_NAME' => $databaseName ] )
			->caller( __METHOD__ )
			->fetchRow();

		if ( !$row ) {
			$this->fatalError( "Could not find the collation of $databaseName." );
		}

		return 'DEFAULT CHARACTER SET ' . $dbw->addQuotes( $row->charset ) .
			' COLLATE ' . $dbw->addQuotes( $row->collation );
	}

	private function getTables( DBConnRef $dbw, string $databaseName ): array {
		return $dbw->newSelectQueryBuilder()
			->select( 'TABLE_NAME' )
			->from( 'information_schema.TABLES' )
			->where( [ 'TABLE_SCHEMA' => $databaseName ] )
			->caller( __METHOD__ )
			->fetchFieldValues();
	}

	private function createNewDatabase(
		DBConnRef $dbw,
		string $newDatabaseName,
		string $dbCollation,
		bool $dryRun
	): void {
		$newDatabaseQuotes = $dbw->addIdentifierQuotes( $newDatabaseName );
		if ( $dryRun ) {
			$this->output( "DRY RUN: Would execute query: CREATE DATABASE {$newDatabaseQuotes} {$dbCollation};\n" );
		} else {
			$dbw->query( "CREATE DATABASE {$newDatabaseQuotes} {$dbCollation};", __METHOD__ );
		}
	}

	private function moveTables(
		DBConnRef $dbw,
		string $oldDatabaseName,
		string $newDatabaseName,
		bool $dryRun
	): void {
		$oldDatabaseQuotes = $dbw->addIdentifierQuotes( $oldDatabaseName );
		$newDatabaseQuotes = $dbw->addIdentifierQuotes( $newDatabaseName );

		$this->tablesMoved[$oldDatabaseName] = [];
		foreach ( $this->getTables( $dbw, $oldDatabaseName ) as $tableName ) {
			$tableQuotes = $dbw->addIdentifierQuotes( $tableName );
			if ( $dryRun ) {
				$this->output( "DRY RUN: Would execute query: RENAME TABLE {$oldDatabaseQuotes}.{$tableQuotes} TO {$newDatabaseQuotes}.{$tableQuotes};\n" );
			} else {
				$this->output( "Moving table $tableName to $newDatabaseQuotes...\n" );
				$dbw->query( "RENAME TABLE {$oldDatabaseQuotes}.{$tableQuotes} TO {$newDatabaseQuotes}.{$tableQuotes};", __METHOD__ );
			}

			$this->tablesMoved[$oldDatabaseName][] = $tableName;
		}
	}

	private function dropDatabaseIfEmpty( DBConnRef $dbw, string $databaseName ): void {
		try {
			$tables = $this->getTables( $dbw, $databaseName );
			if ( $tables ) {
				$this->output( "Did not drop $databaseName because it still has: " . implode( ', ', $tables ) . "\n" );
				return;
			}

			$databaseQuotes = $dbw->addIdentifierQuotes( $databaseName );
			$dbw->query( "DROP DATABASE {$databaseQuotes};", __METHOD__ );
			$this->output( "Dropped empty database $databaseName.\n" );
		} catch ( Throwable $t ) {
			$this->output( "Could not drop $databaseName: {$t->getMessage()}\n" );
		}
	}

	private function sendNotification(
		string $oldDatabaseName,
		string $newDatabaseName
	): void {
		$message = "Hello!\nThis is an automatic notification from CreateWiki notifying you that " .
			"just now {$this->performer} has renamed the following wiki from CreateWiki and " .
			"associated extensions - From $oldDatabaseName to $newDatabaseName.";

		$notificationData = [
			'type' => 'wiki-rename',
			'subject' => 'Wiki Rename Notification',
			'body' => $message,
		];

		$this->getServiceContainer()->get( 'CreateWikiNotificationsManager' )
			->sendNotification(
				data: $notificationData,
				receivers: []
			);
	}

	private function rollbackTables(
		DBConnRef $dbw,
		array $databases,
		string $errorMessage,
		bool $dryRun
	): void {
		try {
			foreach ( $databases as $oldDatabaseName => $newDatabaseName ) {
				$oldDatabaseQuotes = $dbw->addIdentifierQuotes( $oldDatabaseName );
				$newDatabaseQuotes = $dbw->addIdentifierQuotes( $newDatabaseName );

				foreach ( $this->tablesMoved[$oldDatabaseName] ?? [] as $tableName ) {
					$tableQuotes = $dbw->addIdentifierQuotes( $tableName );
					if ( $dryRun ) {
						$this->output( "DRY RUN: Would rollback table $tableName to $oldDatabaseName...\n" );
					} else {
						$this->output( "Rolling back table $tableName to $oldDatabaseName...\n" );
						$dbw->query( "RENAME TABLE {$newDatabaseQuotes}.{$tableQuotes} TO {$oldDatabaseQuotes}.{$tableQuotes};", __METHOD__ );
					}
				}
			}

			$newDatabaseNames = implode( ' and ', $databases );
			if ( $dryRun ) {
				$this->output( "DRY RUN: Rollback simulation complete. You may need to DROP $newDatabaseNames in order to try this again.\n" );
			} else {
				$this->output( "Rollback successful. You may need to DROP $newDatabaseNames in order to try this again.\n" );
			}
		} catch ( Throwable $t ) {
			$this->output( "Rollback failed: {$t->getMessage()}\n" );
			$this->fatalError( "Original error: $errorMessage. Rollback error: {$t->getMessage()}" );
		}
	}
}

// @codeCoverageIgnoreStart
return RenameDatabase::class;
// @codeCoverageIgnoreEnd
