<?php

namespace MediaWiki\Extension\Promoter;

use MediaWiki\Context\IContextSource;
use ReverseChronologicalPager;

class PRAdPager extends ReverseChronologicalPager {

	/** @var bool True if the form is to be created with editable elements */
	protected $editable = false;

	/** @var string Space separated strings to filter ad titles on */
	protected $filter = '';

	/** @var array HTMLFormFields to add to the results before every ad entry */
	protected $prependPrototypes = [];

	/** @var array HTMLFormFields to add to the results after every ad entry */
	protected $appendPrototypes = [];

	/** @var string 'Section' attribute to apply to the ad elements generated */
	protected $formSection = null;

	/**
	 * @param string|null $formSection
	 * @param array $prependPrototypes
	 * @param array $appendPrototypes
	 * @param string $adFilter
	 * @param bool $editable
	 * @param IContextSource|null $context The special page's context; without it
	 *   the pager falls back to RequestContext::getMain()
	 */
	public function __construct( $formSection = null, $prependPrototypes = [],
		$appendPrototypes = [], $adFilter = '', $editable = false,
		?IContextSource $context = null
	) {
		$this->editable = $editable;
		$this->filter = $adFilter;
		parent::__construct( $context );

		$this->prependPrototypes = $prependPrototypes;
		$this->appendPrototypes = $appendPrototypes;
		$this->formSection = $formSection;

		// Override paging defaults
		[ $this->mLimit, $this->mOffset ] = $this->mRequest->getLimitOffsetForUser( $this->getUser(), 20, '' );
		$this->mLimitsShown = [ 20, 50, 100 ];
	}

	/**
	 * @return array|string
	 */
	public function getNavigationBar() {
		if ( isset( $this->mNavigationBar ) ) {
			return $this->mNavigationBar;
		}

		// Sets mNavigation bar with the default text which we will then wrap
		parent::getNavigationBar();

		$this->mNavigationBar = [
			'class' => 'MediaWiki\\Extension\\Promoter\\HTMLAdPagerNavigation',
			'value' => $this->mNavigationBar
		];

		if ( $this->formSection ) {
			$this->mNavigationBar['section'] = $this->formSection;
		}

		return $this->mNavigationBar;
	}

	/**
	 * Set the database query to retrieve all the ads in the database
	 *
	 * @return array of query settings
	 */
	public function getQueryInfo() {
		// When the filter comes in it is space delimited, so break that...
		$likeArray = preg_split( '/\s/', $this->filter );

		// ...and then insert all the wildcards between search terms
		if ( empty( $likeArray ) ) {
			$likeArray = $this->mDb->anyString();
		} else {
			$anyStringToken = $this->mDb->anyString();
			$tempArray = [ $anyStringToken ];
			foreach ( $likeArray as $likePart ) {
				$tempArray[ ] = $likePart;
				$tempArray[ ] = $anyStringToken;
			}
			$likeArray = $tempArray;
		}

		return [
			'tables' => [ 'ads' => 'pr_ads' ],
			'fields' => [ 'ads.ad_name', 'ads.ad_id' ],
			'conds'  => [ 'ads.ad_name' . $this->mDb->buildLike( $likeArray ) ],
		];
	}

	/**
	 * Sort the ad list by ad_id (generally equals reverse chronological)
	 *
	 * @return string
	 */
	public function getIndexField() {
		return 'ads.ad_id';
	}

	/**
	 * Generate the contents of the table pager; intended to be consumed by the HTMLForm
	 *
	 * @param array|\stdClass $row Database row
	 *
	 * @return array HTMLFormElement classes
	 */
	public function formatRow( $row ) {
		$retval = [];

		$adId = $row->ad_id;
		$adName = $row->ad_name;

		// Add the prepend prototypes
		foreach ( $this->prependPrototypes as $prototypeName => $prototypeValues ) {
			$retval[ "{$prototypeName}-{$adId}" ] = $prototypeValues;
		}

		// Now do the ad
		$retval["pr-ad-list-element-$adId"] = [
			'class' => 'MediaWiki\\Extension\\Promoter\\HTMLPromoterAd',
			'ad' => $adName,
			'withlabel' => true,
		];
		if ( $this->formSection ) {
			$retval["pr-ad-list-element-$adId"]['section'] = $this->formSection;
		}

		// Append prototypes
		foreach ( $this->appendPrototypes as $prototypeName => $prototypeValues ) {
			$retval[ $prototypeName . "-$adId" ] = $prototypeValues;
			if ( array_key_exists( 'id', $prototypeValues ) ) {
				$retval[ $prototypeName . "-$adId" ][ 'id' ] .= "-$adId";
			}
		}

		// Set the disabled attribute
		if ( !$this->editable ) {
			foreach ( $retval as $prototypeName => $prototypeValues ) {
				$retval[ $prototypeName ][ 'disabled' ] = true;
			}
		}

		return $retval;
	}

	/**
	 * Get the formatted result list. Calls getStartBody(), formatRow() and
	 * getEndBody(), concatenates the results and returns them.
	 *
	 * @return array
	 */
	public function getBody() {
		if ( !$this->mQueryDone ) {
			$this->doQuery();
		}

		if ( $this->mResult->numRows() ) {
			# Do any special query batches before display
			$this->doBatchLookups();
		}

		# Don't use any extra rows returned by the query
		$numRows = min( $this->mResult->numRows(), $this->mLimit );

		$retval = [];

		if ( $numRows ) {
			if ( $this->mIsBackwards ) {
				for ( $i = $numRows - 1; $i >= 0; $i-- ) {
					$this->mResult->seek( $i );
					$row = $this->mResult->fetchObject();
					$retval += $this->formatRow( $row );
				}
			} else {
				$this->mResult->seek( 0 );
				for ( $i = 0; $i < $numRows; $i++ ) {
					$row = $this->mResult->fetchObject();
					$retval += $this->formatRow( $row );
				}
			}
		} else {
			// TODO: empty value
		}
		return $retval;
	}
}
