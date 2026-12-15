import { test, expect } from '@playwright/test'
import { readFile } from 'node:fs/promises'

test.use({
  baseURL: process.env.TEST_URL || 'http://127.0.0.1:5173',
  channel: process.env.BROWSER_CHANNEL || 'chromium',
  viewport: { width: 1360, height: 900 },
})

const sample = '../sample/enrolments_sample.csv'
const button = (page, name) => page.getByRole('button', { name })
async function upload(page, file) {
  await page.goto('/')
  await page.locator('input[type=file]').setInputFiles(file)
  await expect(page.getByText('Review enrolments')).toBeVisible({ timeout: 300000 })
}

async function apply(page, name = 'Apply changes') {
  await button(page, name).click()
  await button(page, 'Confirm apply').click()
}

test('upload, inspect, filter, download, handle a stale tab and retry a busy apply', async ({ page, context }, info) => {
  test.setTimeout(90000)
  await page.goto('/')
  await expect(button(page, 'Choose file')).toBeVisible()
  await page.screenshot({ path: info.outputPath('upload.png') })
  await button(page, 'CSV guide').click()
  await expect(page.getByRole('dialog')).toContainText('source_updated_at')
  await page.keyboard.press('Escape')
  const other = await context.newPage()
  await upload(other, sample)
  await upload(page, sample)
  await expect(button(page, /^Create/)).toContainText('32')
  await page.screenshot({ path: info.outputPath('review.png') })
  await button(page, 'Next').click()
  await expect(page.locator('tbody tr')).toHaveCount(11)
  await button(page, /Conflict/).click()
  await expect(page.locator('tbody td:first-child')).toHaveText(['15', '16'])
  await button(page, 'Details for line 16').click()
  await expect(page.getByRole('dialog')).toContainText('Multiple roles')
  await page.keyboard.press('Escape')
  await button(page, 'All rows').click()
  await expect(page.locator('.panel > .scroll tbody tr')).toHaveCount(25)
  await page.getByLabel('Reason').selectOption('invalid_email')
  await expect(page.locator('.panel > .scroll tbody td:first-child')).toHaveText(['5'])
  const download = page.waitForEvent('download')
  await page.getByText(/Download rejects/).click()
  const csv = await readFile(await (await download).path(), 'utf8')
  expect(csv.trim().split(/\r?\n/).slice(1).map(line => line.split(',')[10])).toEqual(['5','10','15','16'])

  // Simulate only the first busy response. The retry and concurrent change use PostgreSQL.
  await page.route('**/apply', route => route.fulfill({
    status: 503, json: { error: 'Import lock timed out. Retry this preview.' },
  }), { times: 1 })
  await apply(page)
  await expect(page.getByRole('alert')).toContainText('timed out')
  await apply(page, 'Retry apply')
  await expect(page.getByText('Import complete')).toBeVisible()
  await expect(page.getByRole('status').first()).toContainText('32 created')
  await apply(other)
  await expect(other.getByRole('alert')).toContainText('Refresh')
  await expect(button(other, 'Apply changes')).toBeDisabled()
  await button(other, 'Refresh').click()
  await expect(button(other, /Unchanged/)).toContainText('32')
  await expect(button(other, 'Apply changes')).toBeDisabled()
  await other.setViewportSize({ width: 390, height: 844 })
  await other.screenshot({ path: info.outputPath('mobile.png') })
  expect(await other.evaluate(() => document.documentElement.scrollWidth)).toBe(390)
})

for (const width of [1360, 390]) {
  test('close scrolled row details at width ' + width, async ({ page }) => {
    await page.setViewportSize({ width, height: 720 })
    await upload(page, sample)
    await button(page, /^Details for line 1$/).click()
    const dialog = page.getByRole('dialog', { name: 'Row details' })
    const close = button(dialog, 'Close')
    const top = (await close.boundingBox()).y
    await dialog.getByText('Original CSV fields').click()
    await dialog.locator('details p').last().scrollIntoViewIfNeeded()
    await expect(close).toBeInViewport({ ratio: 1, timeout: 1000 })
    expect((await close.boundingBox()).y).toBeCloseTo(top, 0)
    await close.click()
    await expect(dialog).not.toBeVisible()
  })
}

test('a rejected row distinguishes unconverted timestamps from UTC', async ({ page }) => {
  await upload(page, sample)
  await button(page, /^Details for line 5$/).click()
  const dialog = page.getByRole('dialog')
  await expect(dialog).toContainText('2026-03-27T09:00:00')
  await expect(dialog).toContainText('original input')
})

test('mobile review shows the entire first record without horizontal scrolling', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 })
  await upload(page, sample)
  const first = await page.locator('tbody tr').first().boundingBox()
  expect(first.width).toBeLessThan(390)
  await expect(page.getByRole('button', { name: 'Details for line 1', exact: true })).toBeInViewport()
})

test('page a large upload and find both distant conflicts', async ({ page }) => {
  test.skip(!process.env.UI_LOAD_TEST, 'Set UI_LOAD_TEST=1 for 200,000 records')
  test.setTimeout(360000)
  const [header, row] = (await readFile(sample, 'utf8')).split(/\r?\n/)
  const lines = Array.from({ length: 199999 }, (_, i) => row.replace('user1@', 'bulk' + (i+1) + '@'))
  lines.push(lines[0].replace('student', 'teacher'))
  await upload(page, { name: 'bulk.csv', mimeType: 'text/csv', buffer: Buffer.from(header + '\n' + lines.join('\n')) })
  await expect(button(page, /^Create/)).toContainText('199,998')
  await expect(page.locator('tbody tr')).toHaveCount(25)
  await button(page, 'Next').click()
  await expect(page.locator('tbody td').first()).toHaveText('26')
  await button(page, /Conflict/).click()
  await expect(page.locator('tbody td:first-child')).toHaveText(['1', '200000'])
})
