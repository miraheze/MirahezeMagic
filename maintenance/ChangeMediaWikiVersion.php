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
 * @ingroup MirahezeMagic
 * @author Universal Omega
 * @version 2.0
 */

use Miraheze\MirahezeMagic\Maintenance\Base\WikiSelectionMaintenance;
use MirahezeFunctions;

class ChangeMediaWikiVersion extends WikiSelectionMaintenance {

	public function __construct() {
		parent::__construct();

		$this->addDescription( 'Change the MediaWiki version for a specific wiki or a list of wikis from a text file.' );

		$this->addOption( 'mwversion', 'Sets the wikis requested to a different MediaWiki version.', true, true );
		$this->addOption( 'dry-run', 'Performs a dry run without making any changes to the wikis.' );
	}

	public function execute() {
		$dbnames = $this->getSelectedWikis();

		$remoteWikiFactory = $this->getServiceContainer()->get( 'RemoteWikiFactory' );

		foreach ( $dbnames as $dbname ) {
			$newVersion = $this->getOption( 'mwversion' );
			if ( is_dir( "/srv/mediawiki/$newVersion" ) ) {
				$remoteWiki = $remoteWikiFactory->newInstance( $dbname );
				$remoteWiki->disableResetDatabaseLists();
				$oldVersion = MirahezeFunctions::getMediaWikiVersion( $dbname );
				if ( $this->hasOption( 'dry-run' ) ) {
					$this->output( "Dry run: Would upgrade $dbname from $oldVersion to $newVersion\n" );
					continue;
				}

				$remoteWiki->setExtraFieldData(
					'mediawiki-version', $newVersion, default: $oldVersion
				);

				$remoteWiki->commit();
				$this->output( "Upgraded $dbname from $oldVersion to $newVersion\n" );
			}
		}

		$dataStore = $this->getServiceContainer()->get( 'CreateWikiDataStore' );
		$dataStore->resetDatabaseLists( isNewChanges: true );
	}
}

// @codeCoverageIgnoreStart
return ChangeMediaWikiVersion::class;
// @codeCoverageIgnoreEnd
