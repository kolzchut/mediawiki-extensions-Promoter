<?php

namespace MediaWiki\Extension\Promoter\Tests\Integration;

use ErrorPageError;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Promoter\Ad;
use MediaWiki\Extension\Promoter\Special\SpecialPromoterAds;
use MediaWiki\Request\FauxRequest;
use MediaWiki\SpecialPage\SpecialPage;
use PermissionsError;
use SpecialPageTestBase;
use User;
use Wikimedia\Rdbms\IConnectionProvider;

/**
 * Special:PromoterAds: who may view the ad list and the ad editor, that the
 * ad list's bulk actions run only on a POST carrying a valid edit token, that
 * the list's create action works, and that building the page object touches
 * neither the session nor the database.
 *
 * @group Database
 * @covers \MediaWiki\Extension\Promoter\Special\SpecialPromoterAds
 */
class SpecialPromoterAdsTest extends SpecialPageTestBase {

	private const AD_NAME = 'PromoterSpecialTestAd';

	protected function setUp(): void {
		parent::setUp();
		$this->tablesUsed = array_merge(
			$this->tablesUsed ?? [],
			[ 'pr_ads', 'pr_adlinks', 'pr_ad_log', 'pr_campaigns', 'page', 'revision', 'archive' ]
		);
	}

	/** @inheritDoc */
	protected function newSpecialPage() {
		return new SpecialPromoterAds( $this->getServiceContainer()->getConnectionProvider() );
	}

	private function makeUser( bool $admin ): User {
		$user = $this->getMutableTestUser()->getUser();
		$this->overrideUserPermissions(
			$user,
			$admin ? [ 'promoter-admin', 'edit' ] : [ 'edit' ]
		);
		return $user;
	}

	/**
	 * Create an ad that no campaign is bound to, so it can be removed.
	 */
	private function makeUnboundAd( User $admin ): int {
		$this->assertTrue( Ad::addAd( self::AD_NAME, 'body', 'caption', '', $admin ) );
		$id = Ad::fromName( self::AD_NAME )->getId();
		$this->assertIsInt( $id );
		return $id;
	}

	private function countAds( string $name = self::AD_NAME ): int {
		return (int)$this->getDb()->newSelectQueryBuilder()
			->select( 'COUNT(*)' )
			->from( 'pr_ads' )
			->where( [ 'ad_name' => $name ] )
			->caller( __METHOD__ )
			->fetchField();
	}

	public static function provideSubPages(): array {
		return [
			'ad list' => [ '' ],
			'ad editor' => [ 'edit/' . self::AD_NAME ],
		];
	}

	/**
	 * @dataProvider provideSubPages
	 */
	public function testAnonymousUserIsRefused( string $subPage ): void {
		$this->makeUnboundAd( $this->makeUser( true ) );
		$anon = $this->getServiceContainer()->getUserFactory()->newAnonymous();

		$this->expectException( PermissionsError::class );
		$this->executeSpecialPage( $subPage, new FauxRequest(), 'qqx', $anon );
	}

	/**
	 * @dataProvider provideSubPages
	 */
	public function testRegisteredUserWithoutRightIsRefused( string $subPage ): void {
		$this->makeUnboundAd( $this->makeUser( true ) );

		$this->expectException( PermissionsError::class );
		$this->executeSpecialPage( $subPage, new FauxRequest(), 'qqx', $this->makeUser( false ) );
	}

	public function testAdminCanViewAdList(): void {
		$admin = $this->makeUser( true );
		$id = $this->makeUnboundAd( $admin );

		[ $html ] = $this->executeSpecialPage( '', new FauxRequest(), 'qqx', $admin );

		$this->assertStringContainsString( "wpapplyTo-$id", $html );
	}

	public function testRemoveOnGetDeletesNothing(): void {
		$admin = $this->makeUser( true );
		$id = $this->makeUnboundAd( $admin );

		$request = new FauxRequest(
			[ 'wpaction' => 'remove', "wpapplyTo-$id" => '1' ],
			false
		);
		$this->executeSpecialPage( '', $request, 'qqx', $admin );

		$this->assertSame( 1, $this->countAds(), 'A GET must not remove an ad' );
	}

	public function testRemoveOnPostWithBadTokenDeletesNothing(): void {
		$admin = $this->makeUser( true );
		$id = $this->makeUnboundAd( $admin );

		// An explicit token stops SpecialPageExecutor from filling in a valid one.
		$request = new FauxRequest(
			[ 'wpaction' => 'remove', "wpapplyTo-$id" => '1', 'wpEditToken' => 'bogus+\\' ],
			true
		);
		$this->executeSpecialPage( '', $request, 'qqx', $admin );

		$this->assertSame( 1, $this->countAds(), 'A POST with a bad token must not remove an ad' );
	}

	public function testRemoveOnPostWithoutTokenDeletesNothing(): void {
		$admin = $this->makeUser( true );
		$id = $this->makeUnboundAd( $admin );

		// SpecialPageExecutor adds a valid token to any POST that lacks one, so
		// an empty token stands in for "no token".
		$request = new FauxRequest(
			[ 'wpaction' => 'remove', "wpapplyTo-$id" => '1', 'wpEditToken' => '' ],
			true
		);
		$this->executeSpecialPage( '', $request, 'qqx', $admin );

		$this->assertSame( 1, $this->countAds(), 'A POST without a token must not remove an ad' );
	}

	/**
	 * Control for the tests above: the same request, posted with a valid token,
	 * does remove the ad. Without it those tests could pass because the remove
	 * path is broken rather than guarded.
	 */
	public function testRemoveOnPostWithValidTokenDeletesTheAd(): void {
		$admin = $this->makeUser( true );
		$id = $this->makeUnboundAd( $admin );

		// No wpEditToken: SpecialPageExecutor fills in the performer's valid token.
		$request = new FauxRequest(
			[ 'wpaction' => 'remove', "wpapplyTo-$id" => '1' ],
			true
		);
		$this->executeSpecialPage( '', $request, 'qqx', $admin );

		$this->assertSame( 0, $this->countAds(), 'A tokened POST should remove the ad' );
	}

	/**
	 * The ad list's "add ad" dialog posts the list form with the create action
	 * and the new name. That used to be a TypeError, because the page passed
	 * null for the ad's caption and link.
	 */
	public function testCreateOnPostWithValidTokenCreatesTheAd(): void {
		$admin = $this->makeUser( true );
		$name = 'PromoterSpecialCreatedAd';

		// No wpEditToken: SpecialPageExecutor fills in the performer's valid token.
		$request = new FauxRequest(
			[ 'wpaction' => 'create', 'wpnewAdName' => $name ],
			true
		);
		[ , $response ] = $this->executeSpecialPage( '', $request, 'qqx', $admin );

		$this->assertSame( 1, $this->countAds( $name ), 'A tokened create POST should add the ad' );
		$ad = Ad::fromName( $name );
		$this->assertSame( '', $ad->getCaption() );
		$this->assertSame( '', $ad->getMainLink() );
		// Compare with the title the page builds, not a literal path: the URL
		// carries the special page's alias in the wiki's content language.
		$this->assertSame(
			SpecialPage::getTitleFor( 'PromoterAds', "edit/$name" )->getFullURL(),
			$response->getHeader( 'Location' ),
			'Creating an ad should redirect to its editor'
		);

		$logged = $this->getDb()->newSelectQueryBuilder()
			->select( 'adlog_action' )
			->from( 'pr_ad_log' )
			->where( [ 'adlog_ad_name' => $name ] )
			->caller( __METHOD__ )
			->fetchField();
		$this->assertSame( 'created', $logged, 'The creation should be logged in pr_ad_log' );
	}

	/**
	 * Asking for the editor of an ad that does not exist shows the "ad doesn't
	 * exist" error page. It used to be a TypeError (HTTP 500), because the ad
	 * name went to ErrorPageError as a string where it takes an array.
	 */
	public function testEditorForMissingAdShowsErrorPage(): void {
		$admin = $this->makeUser( true );
		$name = 'PromoterSpecialMissingAd';

		try {
			$this->executeSpecialPage( "edit/$name", new FauxRequest(), 'qqx', $admin );
			$this->fail( 'Expected ErrorPageError was not thrown' );
		} catch ( ErrorPageError $e ) {
			$this->assertSame( 'promoter-ad-doesnt-exists', $e->msg );
			$this->assertSame( [ $name ], $e->params );
		}
	}

	/**
	 * Cloning an ad onto a name that is already taken shows the "ad already
	 * exists" error page, which had the same string-for-array defect.
	 */
	public function testCloneOntoExistingAdShowsErrorPage(): void {
		$admin = $this->makeUser( true );
		$this->makeUnboundAd( $admin );
		// The ad's own name is taken. A second ad would mean a second page save
		// in one test, which Semantic MediaWiki cannot do against the test
		// database's temporary tables (MySQL error 1137).
		$taken = self::AD_NAME;

		// The editor form posts its required fields with every action. No
		// wpEditToken: SpecialPageExecutor fills in the performer's valid token.
		$request = new FauxRequest(
			[
				'wpaction' => 'clone',
				'wpcloneName' => $taken,
				'wpad-title' => 'caption',
				'wpad-body' => 'body',
			],
			true
		);
		try {
			$this->executeSpecialPage( 'edit/' . self::AD_NAME, $request, 'qqx', $admin );
			$this->fail( 'Expected ErrorPageError was not thrown' );
		} catch ( ErrorPageError $e ) {
			$this->assertSame( 'promoter-ad-already-exists', $e->msg );
			$this->assertSame( [ $taken ], $e->params );
		}
		$this->assertSame( 1, $this->countAds(), 'The taken name must still name one ad' );
	}

	/**
	 * The page object is also built where it is never executed, for example
	 * for Special:SpecialPages, and for visitors who will be refused. Building
	 * it must not start a session or query the database.
	 */
	public function testConstructionTouchesNoSessionAndNoDatabase(): void {
		$dbProvider = $this->createNoOpMock( IConnectionProvider::class );
		$this->setService( 'ConnectionProvider', $dbProvider );

		$request = new FauxRequest();
		RequestContext::getMain()->setRequest( $request );

		$page = $this->getServiceContainer()->getSpecialPageFactory()->getPage( 'PromoterAds' );

		$this->assertInstanceOf( SpecialPromoterAds::class, $page );
		$this->assertFalse(
			$request->getSession()->isPersistent(),
			'Building the page must not persist a session'
		);
	}
}
