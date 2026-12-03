import { test, expect } from '@playwright/test'
import { loginToAdmin, waitForReload } from '../helpers/admin'

/**
 * Pay on account (billing_statement) from the Magento admin.
 *
 * Needs a customer whose Mondu buyer is accepted and was onboarded through the Digital Trade
 * Account, given by PAY_ON_ACCOUNT_CUSTOMER_EMAIL.
 */
const CUSTOMER_EMAIL = process.env.PAY_ON_ACCOUNT_CUSTOMER_EMAIL || ''
const PRODUCT_SKU = '24-MB04'

test.use({ video: 'on' })

test('Admin order with Pay on account for an approved Mondu buyer', async ({ page }) => {
  test.skip(!CUSTOMER_EMAIL, 'PAY_ON_ACCOUNT_CUSTOMER_EMAIL is not set')
  test.setTimeout(180_000)

  await loginToAdmin(page)
  await page.locator('#menu-magento-sales-sales > a').click()
  await page.locator('#menu-magento-sales-sales .item-sales-order a').click()
  await page.getByRole('button', { name: 'Create New Order' }).click()
  await page.waitForLoadState('networkidle')

  const emailFilter = page.locator('#sales_order_create_customer_grid_filter_email')
  await emailFilter.fill(CUSTOMER_EMAIL)
  await emailFilter.press('Enter')
  await waitForReload(page)
  await page.locator('#sales_order_create_customer_grid_table tbody tr', { hasText: CUSTOMER_EMAIL }).first().click()

  const items = page.locator('#order-items')
  const storeRadio = page.locator('#order-store-selector input[type="radio"]:visible').first()
  await page
    .locator('#order-items:visible, #order-store-selector input[type="radio"]:visible')
    .first()
    .waitFor({ state: 'visible', timeout: 30_000 })
  if (await storeRadio.isVisible()) {
    await storeRadio.check()
  }
  await items.waitFor({ state: 'visible', timeout: 30_000 })

  await page.getByRole('button', { name: 'Add Products' }).click()
  const skuFilter = page.locator('#sales_order_create_search_grid_filter_sku')
  await skuFilter.fill(PRODUCT_SKU)
  await skuFilter.press('Enter')
  await waitForReload(page)
  const productRow = page.locator('#sales_order_create_search_grid_table tbody tr', { hasText: PRODUCT_SKU }).first()
  await productRow.locator('input[type="checkbox"]').check()
  await page.getByRole('button', { name: 'Add Selected Product(s) to Order' }).click()
  await waitForReload(page)
  await expect(page.locator('#order-items_grid')).toContainText(PRODUCT_SKU, { timeout: 30_000 })

  const billing = (field: string) => page.locator(`#order-billing_address_${field}`)
  if (!(await billing('company').inputValue())) {
    await billing('company').fill('Mondu GmbH')
  }
  if (!(await billing('telephone').inputValue())) {
    await billing('telephone').fill('+493031196513')
    await billing('telephone').blur()
    await waitForReload(page)
  }

  await page.locator('#order-shipping-method-summary a').click()
  await waitForReload(page)
  await page.locator('#s_method_flatrate_flatrate').check()
  await waitForReload(page)

  const payOnAccount = page.locator('#p_method_mondubillingstatement')
  await expect(payOnAccount).toBeVisible({ timeout: 15_000 })
  await payOnAccount.check()
  await waitForReload(page)
  await page.screenshot({ path: 'test-results/pay-on-account-admin-payment.png', fullPage: true })

  await page.locator('#submit_order_top_button').click()
  await expect(page.locator('.message-success, .message-error').first()).toBeVisible({ timeout: 60_000 })
  const messages = await page.locator('.message-success, .message-error').allTextContents()
  console.log(`Messages: ${messages.join(' | ')}`)
  await expect(page.locator('.message-success')).toContainText('You created the order')

  const title = await page.locator('.page-title').textContent()
  console.log(`Order: ${title?.trim()} ${page.url()}`)
  const comments = await page.locator('.note-list-comment').allTextContents()
  console.log(`Comments: ${comments.map(c => c.trim()).join(' | ')}`)
})
