<?php

namespace MediaWiki\Extension\Promoter\Special;

use DateTime;
use ErrorPageError;
use Exception;
use MediaWiki\Extension\Promoter\Ad;
use MediaWiki\Extension\Promoter\AdCampaign;
use MediaWiki\Extension\Promoter\AdDataException;
use MediaWiki\Extension\Promoter\AdExistenceException;
use MediaWiki\Extension\Promoter\PRAdPager;
use MediaWiki\Extension\Promoter\PromoterHtmlForm;
use MWException;
use MWTimestamp;
use SpecialPage;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Timestamp\TimestampException;

/**
 * Special page for management of Promoter ads
 */
class SpecialPromoterAds extends SpecialPromoter {
	/** @var string Name of the ad we're currently editing */
	protected string $adName = '';

	/** @var string Filter to apply to the ad search when generating the list */
	protected string $adFilterString = '';

	/** @var string Language code to render preview materials in */
	protected $adLanguagePreview;

	/** @var bool If true, form execution must stop and the page will be redirected */
	protected bool $adFormRedirectRequired = false;

	/**
	 * SpecialPromoterAds constructor.
	 *
	 * The page object is also built where it is never executed, such as for
	 * Special:SpecialPages, so this must not touch the session or the database.
	 *
	 * @param IConnectionProvider $dbProvider
	 * @param string $name
	 */
	public function __construct( IConnectionProvider $dbProvider, $name = 'PromoterAds' ) {
		parent::__construct( $dbProvider, $name );
	}

	/**
	 * Whether this special page is listed in Special:SpecialPages
	 * @return bool
	 */
	public function isListed(): bool {
		return false;
	}

	/**
	 * Handle all the different types of page requests determined by $action
	 *
	 * Valid actions are:
	 *    Null      - Display a list of ads
	 *    Edit      - Edits an existing ad
	 *
	 * @param string $subPage
	 *
	 * @throws ErrorPageError
	 */
	public function execute( $subPage ): void {
		// Do all the common setup
		$this->setHeaders();
		$this->checkPermissions();
		$this->editable = $this->getUser()->isAllowed( 'promoter-admin' );

		// The forms below carry an edit token, which needs a persistent session.
		// Only a user who passed the rights check gets this far.
		$this->getRequest()->getSession()->persist();

		// User settable text for some custom message, like usage instructions
		$this->getOutput()->setPageTitleMsg( $this->msg( 'campaignad' ) );
		$this->getOutput()->addWikiMsg( 'promoter-summary' );
		$this->getOutput()->addModules( 'ext.discovery' );

		// Now figure out wth to display
		$parts = explode( '/', $subPage );
		$action = ( isset( $parts[0] ) && $parts[0] ) ? $parts[0] : 'list';

		switch ( strtolower( $action ) ) {
			case 'list':
				// Display the list of ads
				$this->showAdList();
				break;

			case 'edit':
				// Display the ad editor form
				if ( array_key_exists( 1, $parts ) ) {
					$this->adName = $parts[1];
					$this->showAdEditor();
				} else {
					throw new ErrorPageError( 'campaignad', 'promoter-generic-error' );
				}
				break;

			/*
			case 'preview':

				break;
			*/
			default:
				// Something went wrong; display error page
				throw new ErrorPageError( 'campaignad', 'promoter-generic-error' );
		}
	}

	/**
	 * Process the 'ad list' form and display a new one.
	 */
	protected function showAdList(): void {
		$out = $this->getOutput();
		$out->setPageTitleMsg( $this->msg( 'promoter-manage-ads' ) );
		$out->addModules( 'ext.promoter.adminUi.adManager' );

		// The filter is a plain GET parameter (see admanager.js), so read it here
		// rather than only when the form is submitted.
		$this->setFilterFromUrl();

		// Process the form that we sent out. Only a POST carrying a valid edit
		// token reaches the submit callback, which can create and delete ads.
		$formDescriptor = $this->generateAdListForm( $this->adFilterString );
		$htmlForm = new PromoterHtmlForm( $formDescriptor, $this->getContext() );
		$htmlForm->setSubmitCallback( [ $this, 'processAdList' ] );
		$formResult = $htmlForm->prepareForm()->tryAuthorizedSubmit();

		if ( $this->adFormRedirectRequired ) {
			return;
		}

		// Re-generate the form in case they changed the filter string, archived something,
		// deleted something, etc...
		$formDescriptor = $this->generateAdListForm( $this->adFilterString );
		$htmlForm = new PromoterHtmlForm( $formDescriptor, $this->getContext() );

		$htmlForm->setId( 'pr-ad-manager' )->
			suppressDefaultSubmit()->
			setDisplayFormat( 'div' )->
			prepareForm()->
			displayForm( $formResult );
	}

	/**
	 * Generates the HTMLForm entities for the 'ad list' form.
	 *
	 * @param string $filter Filter to use for the ad list
	 *
	 * @return array of HTMLForm entities
	 */
	protected function generateAdListForm( string $filter = '' ): array {
		// --- Create the ad search form --- //
		$formDescriptor = [
			'adNameFilter' => [
				'section' => 'header/ad-search',
				'class' => 'HTMLTextField',
				// 'cssclass' => 'form-control',
				'placeholder' => $this->msg( 'promoter-filter-ad-prompt' ),
				'filter-callback' => [ $this, 'sanitizeSearchTerms' ],
				'default' => $filter,
			],
			'filterApply' => [
				'section' => 'header/ad-search',
				'class' => 'HTMLSubmitField',
				// 'cssclass' => 'btn',
				'default' => $this->msg( 'promoter-filter-ad-submit' )->text(),
			]
		];

		// --- Create the management options --- //
		$formDescriptor += [
			'selectAllAds' => [
				'section' => 'header/ad-bulk-manage',
				'class' => 'HTMLCheckField',
				// 'cssclass' => 'checkbox',
				'disabled' => !$this->editable,
			],
			/* TODO: Actually enable this feature
			'archiveSelectedAds' => array(
				'section' => 'header/ad-bulk-manage',
				'class' => 'HTMLButtonField',
				'cssclass' => 'btn',
				'default' => 'Archive',
				'disabled' => !$this->editable,
			),
			*/
			'deleteSelectedAds' => [
				'section' => 'header/ad-bulk-manage',
				'class' => 'HTMLButtonField',
				// 'cssclass' => 'btn danger ',
				'default' => $this->msg( 'promoter-remove' )->text(),
				'disabled' => !$this->editable,
			],
			'addNewAd' => [
				'section' => 'header/one-off',
				'class' => 'HTMLButtonField',
				// 'cssclass' => 'btn',
				'default' => $this->msg( 'promoter-add-ad' )->text(),
				'disabled' => !$this->editable,
			],
			'newAdName' => [
				'section' => 'addAd',
				'class' => 'HTMLTextField',
				// 'cssclass' => 'form-control',
				'disabled' => !$this->editable,
				'label' => $this->msg( 'promoter-ad-name' )->text(),
			],
			'action' => [
				'type' => 'hidden',
			]
		];

		// --- Add all the ads via the fancy pager object ---
		$pager = new PRAdPager(
			'ad-list',
			[
				 'applyTo' => [
					 'section' => 'ad-list',
					 'class' => 'HTMLCheckField',
					 'cssclass' => 'pr-adlist-check-applyto',
				 ]
			],
			[],
			$filter,
			$this->editable,
			$this->getContext()
		);
		$formDescriptor[ 'topPagerNav' ] = $pager->getNavigationBar();
		$formDescriptor += $pager->getBody();
		$formDescriptor[ 'bottomPagerNav' ] = $pager->getNavigationBar();

		return $formDescriptor;
	}

	/**
	 * Callback function from the showAdList() form that actually processes the
	 * response data.
	 *
	 * @param array $formData
	 *
	 * @return null|string|array
	 * @throws AdDataException
	 * @throws MWException
	 */
	public function processAdList( $formData ) {
		$this->setFilterFromUrl();

		if ( $formData[ 'action' ] && $this->editable ) {
			switch ( strtolower( $formData[ 'action' ] ) ) {
				case 'create':
					// Attempt to create a new ad and redirect; we validate here because it's
					// a hidden field and that doesn't work so well with the form
					if ( !Ad::isValidAdName( $formData[ 'newAdName' ] ) ) {
						return $this->msg( 'promoter-ad-name-error' );
					} else {
						$this->adName = $formData[ 'newAdName' ];
					}

					if ( Ad::fromName( $this->adName )->exists() ) {
						return $this->msg( 'promoter-ad-already-exists', $this->adName )->text();
					} else {
						// A new ad starts empty; its caption and link are set in the editor.
						$retval = Ad::addAd(
							$this->adName,
							'',
							'',
							'',
							$this->getUser()
						);

						if ( $retval && $retval !== true ) {
							// Something failed; display error to user
							return $this->msg( $retval )->text();
						} else {
							$this->getOutput()->redirect(
								SpecialPage::getTitleFor( 'PromoterAds', "edit/{$this->adName}" )->
									getFullURL()
							);
							$this->adFormRedirectRequired = true;
						}
					}
					break;

				case 'archive':
					return ( 'Archiving not yet implemented!' );

				case 'remove':
					$failed = [];
					foreach ( $formData as $element => $value ) {
						$parts = explode( '-', $element, 2 );
						if ( ( $parts[0] === 'applyTo' ) && ( $value === true ) ) {
							try {
								Ad::removeAd( (int)$parts[1], $this->getUser() );
							} catch ( Exception $ex ) {
								$failed[] = $parts[1];
							}
						}
					}
					if ( $failed ) {
						return 'some ads were not deleted';
					}
					break;
			}
		} elseif ( $formData[ 'action' ] ) {
			// Oh noes! The l33t hakorz are here...
			return $this->msg( 'promoter-generic-error' )->text();
		}

		return null;
	}

	/**
	 * Display the ad editor and process edits
	 */
	protected function showAdEditor(): void {
		$out = $this->getOutput();
		$out->addModules( 'ext.promoter.adminUi.adEditor' );

		if ( !Ad::isValidAdName( $this->adName ) ) {
			throw new ErrorPageError( 'campaignad', 'promoter-ad-name-error' );
		}
		$out->setPageTitle( $this->adName );

		// Generate the form
		$formDescriptor = $this->generateAdEditForm();

		// Now begin form processing
		$htmlForm = new PromoterHtmlForm( $formDescriptor, $this->getContext(), 'promoter' );
		$htmlForm->setSubmitCallback( [ $this, 'processEditAd' ] );
		$formResult = $htmlForm->prepareForm()->tryAuthorizedSubmit();

		if ( $this->adFormRedirectRequired ) {
			return;
		}

		// Recreate the form because something could have changed
		$formDescriptor = $this->generateAdEditForm();

		$htmlForm = new PromoterHtmlForm( $formDescriptor, $this->getContext(), 'promoter' );
		$htmlForm->setSubmitCallback( [ $this, 'processEditAd' ] )->setId( 'pr-ad-editor' );

		// Push the form back to the user
		$htmlForm->suppressDefaultSubmit()->
			setId( 'pr-ad-editor' )->
			setDisplayFormat( 'div' )->
			prepareForm()->
			displayForm( $formResult );
	}

	/**
	 * @return array
	 * @throws AdDataException
	 * @throws AdExistenceException
	 * @throws ErrorPageError
	 * @throws MWException
	 * @throws TimestampException
	 */
	protected function generateAdEditForm(): array {
		$ad = Ad::fromName( $this->adName );
		try {
			$adSettings = $ad->getAdSettings();
		} catch ( MWException $e ) {
			throw new ErrorPageError( 'promoter', 'promoter-ad-doesnt-exists', [ $this->adName ] );
		}
		$formDescriptor = [];

		$formDescriptor['ad-active'] = [
			'section' => 'settings',
			'type' => 'check',
			'disabled' => !$this->editable,
			'label-message' => 'promoter-ad-active',
			'default' => $adSettings['active'],
			'cssclass' => 'separate-form-element',
		];

		/* --- Ad Settings --- */
		/*
		$formDescriptor['ad-class'] = array(
			'section' => 'settings',
			'type' => 'selectorother',
			'disabled' => !$this->editable,
			'label-message' => 'promoter-ad-class',
			'help-message' => 'promoter-ad-class-desc',
			'options' => Ad::getAllUsedCategories(),
			'size' => 30,
			'maxlength'=> 255,
			//'default' => $ad->getCategory(),
		);
		*/

		$selected = [];
		if ( $adSettings[ 'anon' ] === 1 ) {
			$selected[] = 'anonymous';
		}
		if ( $adSettings[ 'user' ] === 1 ) {
			$selected[] = 'user';
		}
		$formDescriptor[ 'display-to' ] = [
			'section' => 'settings',
			'type' => 'multiselect',
			'disabled' => !$this->editable,
			'label-message' => 'promoter-ad-display',
			'options' => [
				$this->msg( 'promoter-ad-user' )->text() => 'user',
				$this->msg( 'promoter-ad-anonymous' )->text() => 'anonymous'
			],
			'default' => $selected,
			'cssclass' => 'separate-form-element',
		];

		$selectedTags = [];
		if ( $adSettings[ 'new' ] === 1 ) {
			$selectedTags[] = 'new';
		}
		$formDescriptor[ 'ad-tags' ] = [
			'section' => 'settings',
			'type' => 'multiselect',
			'disabled' => !$this->editable,
			'label-message' => 'promoter-ad-tags-label',
			'options' => [
				$this->msg( 'promoter-ad-tag-new' )->text() => 'new'
			],
			'default' => $selectedTags,
			'cssclass' => 'separate-form-element',
		];

		$formDescriptor[ 'ad-date-start' ] = [
			'cssclass' => 'separate-form-element',
			'section' => 'settings',
			'type' => 'date',
			'disabled' => !$this->editable,
			'label-message' => 'promoter-ad-date-start',
			'default' => $ad->getStartDate() ? $ad->getStartDate()->format( 'Y-m-d' ) : ''
		];

		$formDescriptor['ad-date-end'] = [
			'cssclass' => 'separate-form-element',
			'section' => 'settings',
			'type' => 'date',
			'disabled' => !$this->editable,
			'label-message' => 'promoter-ad-date-end',
			'default' => $ad->getEndDate() ? $ad->getEndDate()->format( 'Y-m-d' ) : ''
		];

		/* -- The ad editor -- */

		$formDescriptor[ 'ad-title' ] = [
			'section' => 'edit-ad',
			'type' => 'text',
			'required' => true,
			'default' => $ad->getCaption(),
			'label-message' => 'promoter-ad-title',
			'cssclass' => 'separate-form-element'
		];

		$formDescriptor[ 'ad-link' ] = [
			'section' => 'edit-ad',
			'type' => 'text',
			// 'required' => true,
			'placeholder' => 'שם העמוד',
			'default' => $ad->getMainLink(),
			'label-message' => 'promoter-ad-link',
			'cssclass' => 'separate-form-element'
		];

		if ( !$this->editable ) {
			$formDescriptor[ 'ad-title' ][ 'readonly' ] = true;
			$formDescriptor[ 'ad-link' ][ 'readonly' ] = true;
		}

		$formDescriptor[ 'ad-body' ] = [
			'section' => 'edit-ad',
			'type' => 'textarea',
			'rows' => 5,
			// Cols is 45, same as the regular inputs
			'cols' => 45,
			'required' => true,
			'label-message' => 'promoter-ad-body',
			'placeholder' => '<!-- blank ad -->',
			'default' => $ad->getBodyContent(),
			'cssclass' => 'separate-form-element'
		];

		if ( !$this->editable ) {
			foreach ( $formDescriptor as $item ) {
				$item['readonly'] = 'readonly';
			}
		}

		$links = [];
		foreach ( $ad->getIncludedTemplates() as $titleObj ) {
			$links[] = $this->getLinkRenderer()->makeLink( $titleObj );
		}
		if ( $links ) {
			$formDescriptor[ 'links' ] = [
				'section' => 'edit-ad',
				'type' => 'info',
				'label-message' => 'promoter-templates-included',
				'default' => implode( '<br />', $links ),
				'raw' => true
			];
		}

		/* --- Ad Preview Section --- */
		$formDescriptor[ 'preview' ] = [
			'section' => 'preview',
			'type' => 'info',
		];

		$campaignList    = [];
		$linkedCampaigns = [];

		foreach ( $ad->getLinkedCampaignNames() as $key => $campaignName ) {
			$linkedCampaigns[] = $campaignName;
		}

		foreach ( AdCampaign::getAllCampaignNames() as $campaignName ) {
			$campaignList[$campaignName] = $campaignName;
		}

		$formDescriptor['ad-linked-campaigns'] = [
			'section'  => 'ad-linked-campaigns',
			'type'     => 'multiselect',
			'options'  => $campaignList,
			'default'  => $linkedCampaigns,
			'cssclass' => 'separate-form-element'
		];

		/* --- Form bottom options --- */
		$formDescriptor[ 'save-button' ] = [
			'section' => 'form-actions',
			'class' => 'HTMLSubmitField',
			'default' => $this->msg( 'promoter-save-ad' )->text(),
			'disabled' => !$this->editable,
			'cssclass' => 'pr-formbutton',
			'hidelabel' => true,
		];

		$formDescriptor[ 'clone-button' ] = [
			'section' => 'form-actions',
			'class' => 'HTMLButtonField',
			'default' => $this->msg( 'promoter-clone' )->text(),
			'disabled' => !$this->editable,
			'cssclass' => 'pr-formbutton',
			'hidelabel' => true,
		];

		/* TODO: Add this back in when we can actually support it
		$formDescriptor[ 'archive-button' ] = array(
			'section' => 'form-actions',
			'class' => 'HTMLButtonField',
			'default' => $this->msg( 'promoter-archive-ad' )->text(),
			'disabled' => !$this->editable,
			'cssclass' => 'pr-formbutton',
			'hidelabel' => true,
		);
		*/

		$formDescriptor[ 'delete-button' ] = [
			'section' => 'form-actions',
			'class' => 'HTMLButtonField',
			'default' => $this->msg( 'promoter-delete-ad' )->text(),
			'disabled' => !$this->editable,
			'cssclass' => 'pr-formbutton',
			'hidelabel' => true,
		];

		/* --- Hidden fields and such --- */
		$formDescriptor[ 'cloneName' ] = [
			'section' => 'clone-ad',
			'type' => 'text',
			'disabled' => !$this->editable,
			'label-message' => 'promoter-clone-name',
		];

		$formDescriptor[ 'action' ] = [
			'section' => 'form-actions',
			'type' => 'hidden',
			// The default is save so that we can still save the ad/form if the ad
			// preview has seriously borked JS. Maybe one day we'll be able to get Caja up
			// and working and not have this issue.
			'default' => 'save',
		];

		return $formDescriptor;
	}

	/**
	 * Use a URL parameter to set the filter string for the banner list.
	 */
	protected function setFilterFromUrl(): void {
		// This is the normal param on visible URLs.
		$filterParam = $this->getRequest()->getVal( 'filter', null );
		// If the form was posted the filter parameter'll have a different name.
		if ( $filterParam === null ) {
			$filterParam =
				$this->getRequest()->getVal( 'wpadNameFilter', null );
		}
		// Clean, clean...
		if ( $filterParam !== null ) {
			$this->adFilterString
				= static::sanitizeSearchTerms( $filterParam );
		}
	}

	/**
	 * @param array $formData
	 *
	 * @return string|null
	 * @throws AdDataException
	 * @throws AdExistenceException
	 * @throws ErrorPageError
	 * @throws MWException
	 */
	public function processEditAd( $formData ): ?string {
		// First things first! Figure out what the heck we're actually doing!
		switch ( $formData[ 'action' ] ) {
			case 'delete':
				if ( !$this->editable ) {
					return null;
				}
				try {
					Ad::removeAd( $this->adName, $this->getUser() );
					$this->getOutput()->redirect( $this->getPageTitle( '' )->getCanonicalURL() );
					$this->adFormRedirectRequired = true;
				} catch ( MWException $ex ) {
					return $ex->getMessage() . " <br /> " . $this->msg( 'promoter-ad-still-bound', $this->adName );
				}
				break;

			case 'archive':
				if ( !$this->editable ) {
					return null;
				}
				return 'Archiving currently does not work';

			case 'clone':
				if ( !$this->editable ) {
					return null;
				}
				$newAdName = $formData[ 'cloneName' ];
				try {
					Ad::fromName( $this->adName )->cloneAd( $newAdName, $this->getUser() );
				} catch ( AdExistenceException $e ) {
					throw new ErrorPageError( 'promoter', 'promoter-ad-already-exists', [ $newAdName ] );
				} catch ( AdDataException $e ) {
					throw new ErrorPageError( 'promoter', 'promoter-ad-name-error' );
				}
				$this->getOutput()->redirect(
					$this->getPageTitle( "Edit/$newAdName" )->getCanonicalURL()
				);
				$this->adFormRedirectRequired = true;
				break;

			case 'save':
				// If only one of the date fields was filled, return error
				if (
					( $formData[ 'ad-date-end' ] && !$formData[ 'ad-date-start' ] )
					|| ( !$formData[ 'ad-date-end' ] && $formData[ 'ad-date-start' ] )
				) {
					return $this->msg( 'promoter-ad-inconsistent-dates-error' )->text();
				}

				if ( strtotime( $formData['ad-date-start'] ) > strtotime( $formData['ad-date-end'] ) ) {
					return $this->msg( 'promoter-ad-date-end-bigger-than-date-start' )->text();
				}

				if ( !$this->editable ) {
					return null;
				}
				return $this->processSaveAdAction( $formData );

			default:
				// Nothing was requested, so do nothing
				break;
		}

		return null;
	}

	/**
	 * @param array $formData
	 *
	 * @return null
	 * @throws AdDataException
	 * @throws AdExistenceException
	 */
	protected function processSaveAdAction( $formData ) {
		$startDate = null;
		$endDate = null;

		if ( $formData[ 'ad-date-start' ] ) {
			$startDate = DateTime::createFromFormat(
				'Y-m-d H:i:s', $formData['ad-date-start'] . ' 00:30:00'
			);
			$startDate = new MWTimestamp( $startDate );
		}

		if ( $formData[ 'ad-date-end' ] ) {
			$endDate = DateTime::createFromFormat( 'Y-m-d H:i:s', $formData['ad-date-end'] . ' 23:59:59' );
			$endDate = new MWTimestamp( $endDate );
		}

		$ad = Ad::fromName( $this->adName );

		$activeStatus = $formData['ad-active'];
		$ad->setActiveStatus( $activeStatus );

		$linkedCampaigns       = $ad->getLinkedCampaignNames();
		$campaignsToAddTo      = $formData['ad-linked-campaigns'];
		$campaignsToRemoveFrom = array_diff( $linkedCampaigns, $campaignsToAddTo );

		// Differentiate between added campaigns and linked campaigns to determine which ones
		// should stay intact
		$campaignsToAddTo = array_diff( $campaignsToAddTo, $linkedCampaigns );

		// Get campaign IDs
		$campaignsToAddTo = array_map( static function ( $campaign ) {
			return AdCampaign::getCampaignId( $campaign );
		}, $campaignsToAddTo );

		$campaignsToRemoveFrom = array_map( static function ( $campaign ) {
			return AdCampaign::getCampaignId( $campaign );
		}, $campaignsToRemoveFrom );

		// Add/remove ad from said campaigns
		AdCampaign::addAdToCampaigns( $campaignsToAddTo, $ad->getId() );
		AdCampaign::removeAdForCampaigns( $campaignsToRemoveFrom, $ad->getId() );

		/* --- Ad settings --- */
		$ad->setAllocation(
			in_array( 'anonymous', $formData[ 'display-to' ] ),
			in_array( 'user', $formData[ 'display-to' ] )
		);

		$ad->setTags( $formData[ 'ad-tags' ] );

		$ad->setStartDate( $startDate );
		$ad->setEndDate( $endDate );

		$ad->setCaption( $formData['ad-title'] );
		$ad->setMainLink( $formData['ad-link'] );
		$ad->setBodyContent( $formData[ 'ad-body' ] );

		$ad->save( $this->getUser() );

		return null;
	}

}
