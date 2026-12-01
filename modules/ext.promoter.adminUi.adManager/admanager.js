/**
 * Backing JS for Special:PromoterAds, the ad list view form.
 *
 * This file is part of the Promoter Extension to MediaWiki
 * https://www.mediawiki.org/wiki/Extension:Promoter
 *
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
 */
( function () {

	// Cache DOM references to avoid repeated queries
	const domRefs = {};

	const am = mw.promoter.adminUi.adManager = {
		/**
		 * State tracking variable for the number of items currently selected
		 *
		 * @protected
		 */
		selectedItemCount: 0,

		/**
		 * State tracking variable for the number of items available to be selected
		 *
		 * @protected
		 */
		totalSelectableItems: 0,

		/**
		 * Display the 'Create Ad' dialog
		 *
		 * @return {boolean}
		 */
		doAddAdDialog: function () {
			OO.ui.prompt( mw.msg( 'promoter-ad-name' ), {
				title: mw.msg( 'promoter-add-new-ad-title' ),
				actions: [
					{ action: 'accept', label: mw.msg( 'promoter-add-ad-button' ), flags: [ 'primary', 'progressive' ] },
					{ action: 'reject', label: mw.msg( 'promoter-add-ad-cancel-button' ), flags: 'safe' }
				]
			} ).then( ( adName ) => {
				// We'll submit the real form (outside the dialog).
				// Copy in the entered name before submitting.
				if ( adName !== null ) {
					domRefs.adManagerForm.wpaction.value = 'create';
					domRefs.adManagerForm.wpnewAdName.value = adName;
					domRefs.adManagerForm.submit();
				}
			} );

			// Do not submit the form... that's up to the dialog
			return false;
		},

		/**
		 * Asks the user if they actually wish to delete the selected ads and if yes will submit
		 * the form with the 'remove' action.
		 */
		doRemoveAds: function () {
			OO.ui.confirm( mw.msg( 'promoter-delete-ad-confirm' ), {
				title: mw.msg( 'promoter-delete-ad-title', am.selectedItemCount ),
				actions: [
					{ action: 'accept', label: mw.msg( 'promoter-delete-ad' ), flags: [ 'primary', 'destructive' ] },
					{ action: 'reject', label: mw.msg( 'promoter-delete-ad-cancel' ), flags: 'safe' }
				]
			} ).then( ( confirmed ) => {
				// We'll submit the real form (outside the dialog).
				if ( confirmed ) {
					domRefs.adManagerForm.wpaction.value = 'remove';
					domRefs.adManagerForm.submit();
				}
			} );
		},

		/**
		 * Submits the form with the archive action.
		 */
		doArchiveAds: function () {
			OO.ui.confirm( mw.msg( 'promoter-archive-ad-confirm' ), {
				title: mw.msg( 'promoter-archive-ad-title', am.selectedItemCount ),
				actions: [
					{ action: 'accept', label: mw.msg( 'promoter-archive-ad' ), flags: [ 'primary' ] },
					{ action: 'reject', label: mw.msg( 'promoter-archive-ad-cancel' ), flags: 'safe' }
				]
			} ).then( ( confirmed ) => {
				if ( confirmed ) {
					domRefs.adManagerForm.wpaction.value = 'archive';
					domRefs.adManagerForm.submit();
				}
			} );
		},

		/**
		 * Updates all the ad check boxes when the 'checkAll' check box is clicked
		 */
		checkAllStateAltered: function () {
			const checkBoxes = domRefs.adCheckboxes;
			if ( domRefs.selectAllCheckbox.checked ) {
				am.selectedItemCount = am.totalSelectableItems;
				checkBoxes.forEach( ( checkbox ) => {
					checkbox.checked = true;
				} );
			} else {
				am.selectedItemCount = 0;
				checkBoxes.forEach( ( checkbox ) => {
					checkbox.checked = false;
				} );
			}
			am.checkedCountUpdated();
		},

		/**
		 * Updates the 'checkAll' check box if any of the ad check boxes are checked
		 */
		selectCheckStateAltered: function () {
			if ( this.checked ) {
				am.selectedItemCount++;
			} else {
				am.selectedItemCount--;
			}
			am.checkedCountUpdated();
		},

		/**
		 * Update UI elements based on checked count
		 */
		checkedCountUpdated: function () {
			const selectAllCheck = domRefs.selectAllCheckbox,
				deleteButton = domRefs.deleteButton;

			// Test for "nothing selected" first: with an empty list both counts
			// are 0, and that must not read as "everything selected".
			if ( am.selectedItemCount === 0 ) {
				// Nothing selected
				selectAllCheck.checked = false;
				selectAllCheck.indeterminate = false;
				deleteButton.disabled = true;
			} else if ( am.selectedItemCount === am.totalSelectableItems ) {
				// Everything selected
				selectAllCheck.checked = true;
				selectAllCheck.indeterminate = false;
				deleteButton.disabled = false;
			} else {
				// Some things selected
				selectAllCheck.checked = true;
				selectAllCheck.indeterminate = true;
				deleteButton.disabled = false;
			}
		},

		/**
		 * Reload the page with a URL query for the requested ad name
		 * filter (or lack thereof).
		 *
		 * The filter button is a submit button, so a click would also post the
		 * whole form; stop that and navigate instead.
		 *
		 * @param {Event} [e]
		 */
		applyFilter: function ( e ) {
			if ( e ) {
				e.preventDefault();
			}
			const filterStr = am.sanitizeFilterStr( domRefs.filterInput.value );
			const newUrl = new URL( location.href );

			// If there's a filter, reload with a filter query param.
			// If there's no filter, reload with no such param.
			if ( filterStr.length > 0 ) {
				newUrl.searchParams.set( 'filter', filterStr );
			} else {
				newUrl.searchParams.delete( 'filter' );
			}

			location.replace( newUrl.toString() );
		},

		/**
		 * Filter text box keydown handler; applies the filter when Enter is
		 * pressed, instead of letting Enter submit the form.
		 *
		 * @param {KeyboardEvent} e
		 */
		filterTextBoxKeydown: function ( e ) {
			if ( e.key === 'Enter' ) {
				am.applyFilter( e );
			}
		},

		/**
		 * Remove characters not allowed in ad names. See server-side
		 * Ad::isValidAdName() and
		 * SpecialPromoter::sanitizeSearchTerms().
		 *
		 * @param {string} origFilterStr
		 * @return {string}
		 */
		sanitizeFilterStr: function ( origFilterStr ) {
			return origFilterStr.replace( /[^0-9a-zA-Zא-ת_-]/g, '' );
		}
	};

	// Cache DOM references once on initialization
	domRefs.adManagerForm = document.getElementById( 'pr-ad-manager' );
	domRefs.formSectionAddAd = document.getElementById( 'pr-formsection-addAd' );
	domRefs.formSectionRemoveAd = document.getElementById( 'pr-formsection-removeAd' );
	domRefs.selectAllCheckbox = document.getElementById( 'mw-input-wpselectAllAds' );
	domRefs.deleteButton = document.getElementById( 'mw-input-wpdeleteSelectedAds' );
	domRefs.filterInput = document.getElementById( 'mw-input-wpadNameFilter' );
	domRefs.adCheckboxes = [].slice.call( document.querySelectorAll( 'input.pr-adlist-check-applyto' ) );

	// Attach event handlers using vanilla JS
	document.getElementById( 'mw-input-wpaddNewAd' ).addEventListener( 'click', am.doAddAdDialog );
	domRefs.deleteButton.addEventListener( 'click', am.doRemoveAds );
	// The archive button is commented out in SpecialPromoterAds until archiving
	// works, so wire it only if it is there.
	const archiveButton = document.getElementById( 'mw-input-wparchiveSelectedAds' );
	if ( archiveButton ) {
		archiveButton.addEventListener( 'click', am.doArchiveAds );
	}
	domRefs.selectAllCheckbox.addEventListener( 'click', am.checkAllStateAltered );
	document.getElementById( 'mw-input-wpfilterApply' ).addEventListener( 'click', am.applyFilter );
	domRefs.filterInput.addEventListener( 'keydown', am.filterTextBoxKeydown );

	domRefs.adCheckboxes.forEach( ( checkbox ) => {
		checkbox.addEventListener( 'click', am.selectCheckStateAltered );
		am.totalSelectableItems++;
	} );

	// Some initial display work
	am.checkAllStateAltered();

	// Hide error warning using vanilla JS
	( function () {
		const errorWarn = document.getElementById( 'pr-js-error-warn' );
		if ( errorWarn ) {
			errorWarn.style.display = 'none';
		}
	}() );

}() );
