import { Page, Locator, expect } from '@playwright/test';
import { mwApiLogin } from './mwAuth';

/**
 * Page object for Special:PromoterAds (the ad-manager admin UI) and its
 * OOUI dialogs.
 *
 * Locators are deliberately structural (element ids, ARIA roles, OOUI CSS
 * classes) rather than localized button text, so the suite is not tied to
 * the wiki's content language.
 */
export class PromoterAdsPage {
  readonly page: Page;
  readonly scriptPath: string;

  constructor(page: Page) {
    this.page = page;
    // e.g. "/he" — the language-prefixed path the dev/staging wikis serve under.
    this.scriptPath = process.env.MW_SCRIPT_PATH || '/he';
  }

  /**
   * Log in via the MediaWiki API (`clientlogin`), not the Special:UserLogin
   * form — the form embeds reCAPTCHA on staging, which a headless browser can't
   * solve. The API sets the session cookie in Playwright's shared jar, so the
   * subsequent page navigations run authenticated. See {@link mwApiLogin}.
   */
  async login(username: string, password: string): Promise<void> {
    await mwApiLogin(this.page, username, password);
  }

  async gotoAdManager(): Promise<void> {
    await this.page.goto(`${this.scriptPath}/Special:PromoterAds`);
    await this.page.waitForLoadState('domcontentloaded');
  }

  /**
   * Wait until ResourceLoader has finished with the ad-manager module, and
   * return its final state: `ready`, or `error` if the module threw.
   */
  async adManagerModuleState(): Promise<string> {
    const module = 'ext.promoter.adminUi.adManager';
    await this.page.waitForFunction(
      (name) => {
        const state = (window as any).mw?.loader?.getState(name);
        return state === 'ready' || state === 'error' || state === 'missing';
      },
      module
    );
    return this.page.evaluate((name) => (window as any).mw.loader.getState(name), module);
  }

  selectAllCheckbox(): Locator {
    return this.page.locator('#mw-input-wpselectAllAds');
  }

  filterInput(): Locator {
    return this.page.locator('#mw-input-wpadNameFilter');
  }

  filterButton(): Locator {
    return this.page.locator('#mw-input-wpfilterApply');
  }

  addAdButton(): Locator {
    return this.page.locator('#mw-input-wpaddNewAd');
  }

  removeSelectedButton(): Locator {
    return this.page.locator('#mw-input-wpdeleteSelectedAds');
  }

  adCheckboxes(): Locator {
    return this.page.locator('input.pr-adlist-check-applyto');
  }

  /** The currently-open OOUI dialog window (prompt or confirm). */
  openDialog(): Locator {
    return this.page.getByRole('dialog');
  }

  /**
   * Dismiss any open OOUI dialog by clicking its safe (cancel) action — the
   * reject action is flagged `safe` in both OO.ui.prompt and OO.ui.confirm, so
   * this cancels without confirming and without depending on button text.
   */
  async dismissDialog(): Promise<void> {
    await this.openDialog().locator('.oo-ui-flaggedElement-safe').first().click();
    await expect(this.openDialog()).toBeHidden();
  }
}
