<?php
/**
 * @file
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\Promoter;

use MediaWiki\Installer\DatabaseUpdater;
use MediaWiki\Installer\Hook\LoadExtensionSchemaUpdatesHook;

/**
 * Creates and updates the Promoter tables when update.php runs.
 *
 * Every step checks the live schema first (a table or field that already
 * exists is left alone), so an existing database is not changed.
 */
class PRDatabasePatcher implements LoadExtensionSchemaUpdatesHook {

	/**
	 * @param DatabaseUpdater $updater
	 */
	public function onLoadExtensionSchemaUpdates( $updater ) {
		if ( $updater->getDB()->getType() !== 'mysql' ) {
			return;
		}

		$base = dirname( __DIR__ ) . '/patches';

		// Promoter.sql creates pr_campaigns, pr_ads and pr_adlinks.
		$updater->addExtensionTable( 'pr_campaigns', "$base/Promoter.sql" );
		// pr_ad_log had dropped out of Promoter.sql, so only databases created
		// before 2014 had it. It has its own file so that a database that has the
		// other tables but lacks this one still gets it.
		$updater->addExtensionTable( 'pr_ad_log', "$base/pr_ad_log.sql" );

		$updater->addExtensionField( 'pr_ads', 'ad_tag_new', "$base/pr_ads.patch.ad_tag_new.sql" );
		$updater->addExtensionField( 'pr_ad_log', 'adlog_begin_new', "$base/pr_ad_log.patch.adlog_begin_new.sql" );
		$updater->addExtensionField( 'pr_ad_log', 'adlog_end_new', "$base/pr_ad_log.patch.adlog_end_new.sql" );
		$updater->addExtensionField( 'pr_ads', 'ad_date_start', "$base/pr_ads.patch.ad_date_start.sql" );
		$updater->addExtensionField( 'pr_ads', 'ad_date_end', "$base/pr_ads.patch.ad_date_end.sql" );
		$updater->addExtensionField( 'pr_ads', 'ad_active', "$base/pr_ads.patch.ad_active.sql" );
		$updater->addExtensionField(
			'pr_ad_log', 'adlog_begin_active', "$base/pr_ad_log.patch.adlog_begin_active.sql"
		);
		$updater->addExtensionField(
			'pr_ad_log', 'adlog_end_active', "$base/pr_ad_log.patch.adlog_end_active.sql"
		);
		$updater->dropExtensionField(
			'pr_adlinks', 'adl_weight', "$base/pr_ads.patch.pr_adlinks_drop_adl_weight.sql"
		);
	}
}
