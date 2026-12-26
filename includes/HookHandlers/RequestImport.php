<?php

declare( strict_types = 1 );

namespace Miraheze\MirahezeMagic\HookHandlers;

use MediaWiki\Config\Config;
use MediaWiki\Config\ServiceOptions;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\Shell\Shell;
use Miraheze\ManageWiki\Helpers\Factories\DataStoreFactory;
use Miraheze\ManageWiki\Helpers\Factories\ModuleFactory;
use Miraheze\RequestImport\ConfigNames;
// use Miraheze\RequestImport\Hooks\RequestImportCreateNamespacesHook;
use Miraheze\RequestImport\Hooks\RequestImportGetTargetStateHook;
use Miraheze\RequestImport\Hooks\RequestImportImagesGetFilesHook;
use Miraheze\RequestImport\Hooks\RequestImportStatusUpdateHook;
use Miraheze\RequestImport\Hooks\RequestImportXmlGetFileHook;
use Miraheze\RequestImport\Request\RequestManager;
use Miraheze\RequestImport\Request\RequestStatus;
use Miraheze\RequestImport\Request\RequestType;
use RuntimeException;
use Throwable;
use Wikimedia\Rdbms\IConnectionProvider;
use function array_filter;
use function array_keys;
use function array_merge;
use function array_slice;
use function array_unique;
use function array_values;
use function explode;
use function in_array;
use function is_array;
use function is_string;
use function mb_substr;
use function str_replace;
use function strlen;
use function trim;
use const CONTENT_MODEL_WIKITEXT;

class RequestImport implements
	// RequestImportCreateNamespacesHook,
	RequestImportGetTargetStateHook,
	RequestImportImagesGetFilesHook,
	RequestImportStatusUpdateHook,
	RequestImportXmlGetFileHook
{

	/** The addresses of the licenses that a wiki can pick, as GlobalSettings.php of the configuration sets them. */
	private const array LICENSE_URLS = [
		'cc-by' => 'https://creativecommons.org/licenses/by/4.0',
		'cc-by-nc' => 'https://creativecommons.org/licenses/by-nc/4.0/',
		'cc-by-nc-nd' => 'https://creativecommons.org/licenses/by-nc-nd/4.0/',
		'cc-by-nd' => 'https://creativecommons.org/licenses/by-nd/4.0/',
		'cc-by-sa' => 'https://creativecommons.org/licenses/by-sa/4.0/',
		'cc-by-sa-2-0-kr' => 'https://creativecommons.org/licenses/by-sa/2.0/kr',
		'cc-by-sa-nc' => 'https://creativecommons.org/licenses/by-nc-sa/4.0/',
		'cc-pd' => 'https://creativecommons.org/publicdomain/zero/1.0/',
		'gfdl' => 'https://www.gnu.org/licenses/fdl-1.3.en.html',
		'gpl-v3' => 'https://www.gnu.org/licenses/gpl-3.0-standalone.html',
	];

	private const array LIMITS = [ 'memory' => 0, 'filesize' => 0, 'time' => 0, 'walltime' => 0 ];

	/** In bytes, with room left for the rest of the command. */
	private const int MAX_NAMES_LENGTH = 100000;

	public function __construct(
		private readonly DataStoreFactory $dataStoreFactory,
		private readonly IConnectionProvider $connectionProvider,
		private readonly ModuleFactory $moduleFactory,
		private readonly ServiceOptions $options,
	) {
	}

	public static function factory(
		Config $mainConfig,
		DataStoreFactory $dataStoreFactory,
		IConnectionProvider $connectionProvider,
		ModuleFactory $moduleFactory
	): self {
		return new self(
			$dataStoreFactory,
			$connectionProvider,
			$moduleFactory,
			new ServiceOptions(
				[ ConfigNames::FileExpiryDays, 'MirahezeMagicSwiftKey' ],
				$mainConfig
			)
		);
	}

	/** @inheritDoc */
	public function onRequestImportCreateNamespaces(
		string $target,
		array $namespaces,
		array &$created
	): void {
		// A namespace and its talk namespace are added together, and the ones that cannot be added,
		// such as when the name is taken, are left out so that the others still are.
		foreach ( array_keys( $namespaces ) as $id ) {
			if ( $id % 2 === 1 || !isset( $namespaces[$id + 1] ) ) {
				continue;
			}

			$module = $this->moduleFactory->namespaces( $target );
			if ( $module->exists( $id ) || $module->exists( $id + 1 ) ) {
				continue;
			}

			foreach ( [ $id, $id + 1 ] as $nsId ) {
				$module->modify( $nsId, [
					'name' => str_replace( ' ', '_', $namespaces[$nsId]['name'] ),
					'searchable' => (int)$namespaces[$nsId]['content'],
					'subpages' => 0,
					'content' => (int)$namespaces[$nsId]['content'],
					'contentmodel' => CONTENT_MODEL_WIKITEXT,
					'protection' => '',
					'aliases' => [],
					'core' => 0,
					'additional' => [],
				], maintainPrefix: false );
			}

			if ( $module->getErrors() ) {
				continue;
			}

			// There is nothing to move, as the pages are only added after this.
			$module->disableNamespaceMigrationJob();
			$module->commit();

			$created[] = $id;
			$created[] = $id + 1;
		}
	}

	/** @inheritDoc */
	public function onRequestImportGetTargetState(
		string $target,
		array $requesterGroups,
		?array &$extensions,
		array &$settings,
		array &$rights
	): void {
		$extensions = $this->moduleFactory->extensions( $target )->listNames();
		$settings['allowEntityImport'] = (bool)$this->moduleFactory
			->settings( $target )->list( 'wmgAllowEntityImport' );

		$license = $this->getLicenseUrl( $target );
		if ( $license !== null ) {
			$settings['license'] = [ $license ];
		}

		$fileExtensions = $this->moduleFactory->settings( $target )->list( 'wgFileExtensions' );
		if ( is_array( $fileExtensions ) && $fileExtensions !== [] ) {
			$settings['fileExtensions'] = array_values( $fileExtensions );
		}

		// The live permissions of ManageWiki leave out the additional rights and the read right
		// of private wikis, so the merged data is used. ManageWiki gives everyone read on a wiki
		// that is not private, whether or not the group has a row.
		$isPrivate = $this->dataStoreFactory->newInstance( $target )->isPrivate();
		$permissions = $this->moduleFactory->permissions( $target )->getCachedData( $isPrivate );

		foreach ( [ '*', 'user', ...$requesterGroups ] as $group ) {
			$rights = array_merge( $rights, $permissions[$group]['permissions'] ?? [] );
		}

		if ( !$isPrivate ) {
			$rights[] = 'read';
		}

		$rights = array_values( array_unique( $rights ) );
	}

	/** The address of the license that the content of a wiki is under, or null if it is not under one that has one. */
	private function getLicenseUrl( string $target ): ?string {
		$license = $this->moduleFactory->settings( $target )->list( 'wmgWikiLicense' );

		// A wiki that has not picked a license is under the default one.
		return self::LICENSE_URLS[is_string( $license ) && $license !== '' ? $license : 'cc-by-sa'] ?? null;
	}

	/** @inheritDoc */
	public function onRequestImportImagesGetFiles(
		string $directory,
		RequestManager $requestManager,
		int $offset,
		int $limit
	): void {
		$container = $this->getContainer();
		$authArguments = $this->getAuthArguments();
		$prefix = $requestManager->getSplitFilePath() . '/';

		$batches = [ [ '--prefix', $prefix, '--remove-prefix' ] ];
		if ( $limit > 0 ) {
			$list = Shell::command( 'swift', 'list', $container, '--prefix', $prefix, ...$authArguments )
				->limits( self::LIMITS )
				->disableSandbox()
				->execute();

			$all = array_values( array_filter( explode( "\n", $list->getStdout() ) ) );
			$batches = $this->getBatches( array_slice( $all, $offset, $limit ) );
		}

		foreach ( $batches as $objects ) {
			$result = Shell::command(
				'swift', 'download',
				$container,
				...[ ...$objects, '-D', $directory, ...$authArguments ]
			)->limits( self::LIMITS )
				->disableSandbox()
				->execute();

			if ( $result->getExitCode() !== 0 ) {
				throw new RuntimeException(
					'swift download failed: ' . mb_substr( trim( (string)$result->getStderr() ), -1000 )
				);
			}
		}
	}

	/**
	 * @param string[] $names
	 * @return string[][]
	 */
	private function getBatches( array $names ): array {
		$batches = [];
		$index = 0;
		$length = 0;

		foreach ( $names as $name ) {
			$size = strlen( Shell::escape( $name ) ) + 1;
			if ( $length + $size > self::MAX_NAMES_LENGTH ) {
				$index++;
				$length = 0;
			}

			$batches[$index][] = $name;
			$length += $size;
		}

		return $batches;
	}

	/**
	 * @inheritDoc
	 * @param RequestStatus $oldStatus @phan-unused-param
	 */
	public function onRequestImportStatusUpdate(
		RequestManager $requestManager,
		RequestStatus $newStatus,
		RequestStatus $oldStatus
	): void {
		if ( !in_array( $newStatus, RequestManager::EXPIRABLE_STATUSES, true ) ) {
			return;
		}

		$days = (int)( $this->options->get( ConfigNames::FileExpiryDays )[$newStatus->value] ?? 0 );
		if ( $days <= 0 ) {
			return;
		}

		// The files of an images request are removed by the ExpireFiles maintenance script instead,
		// because every image would need an expiry of its own.
		if ( $requestManager->getType() === RequestType::Images ) {
			return;
		}

		$objectPath = $requestManager->getSplitFilePath();
		$container = $this->getContainer();
		$authArguments = $this->getAuthArguments();
		$expiry = 'X-Delete-After: ' . ( $days * 86400 );

		DeferredUpdates::addCallableUpdate( static function () use (
			$objectPath, $container, $authArguments, $expiry
		): void {
			$logger = LoggerFactory::getInstance( 'MirahezeMagic' );

			try {
				$result = Shell::command(
					'swift', 'post',
					'-H', $expiry,
					$container,
					$objectPath,
					...$authArguments
				)->limits( self::LIMITS )
					->disableSandbox()
					->execute();

				if ( $result->getExitCode() !== 0 ) {
					$logger->warning( 'Failed to set expiry on {object}: {error}', [
						'object' => $objectPath,
						'error' => $result->getStderr(),
					] );
				}
			} catch ( Throwable $e ) {
				$logger->error( 'Failed to set expiry on {object}', [
					'object' => $objectPath,
					'exception' => $e,
				] );
			}
		} );
	}

	/** @inheritDoc */
	public function onRequestImportXmlGetFile(
		string &$filePath,
		RequestManager $requestManager
	): void {
		Shell::command(
			'swift', 'download',
			$this->getContainer(),
			$requestManager->getSplitFilePath(),
			'-o', $filePath,
			...$this->getAuthArguments()
		)->limits( self::LIMITS )
			->disableSandbox()
			->execute();
	}

	private function getContainer(): string {
		$dbr = $this->connectionProvider->getReplicaDatabase( RequestManager::VIRTUAL_DOMAIN );
		return $dbr->getDomainID() === 'metawikibeta' ?
			'miraheze-metawikibeta-requestimport' :
			'miraheze-metawiki-requestimport';
	}

	/** @return string[] */
	private function getAuthArguments(): array {
		return [
			'-A', 'https://swift-lb.wikitide.net/auth/v1.0',
			'-U', 'mw:media',
			'-K', $this->options->get( 'MirahezeMagicSwiftKey' ),
		];
	}
}
