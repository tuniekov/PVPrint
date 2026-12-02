// Виртуальный HTML-принтер: на «Наряде» (gtsCraft) выбрать принтер html и нажать печать — открывается вкладка
// с печатной формой (blob: text/html) со свёрстанной под лист таблицей (@page, .gts-print-table).
//   node tests/e2e/html_printer.mjs [<base>] [<путь страницы наряда>]
// После прогона по http://modx.pl — очистить кэш сайта (страница кэшируется с адресом хоста).
import fs from 'fs'
import path from 'path'
import { pathToFileURL, fileURLToPath } from 'url'
const extras = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../..')
const env = Object.fromEntries(fs.readFileSync(path.join(extras, '.claude/ai_user.env'), 'utf8').split(/\r?\n/).filter(l => /=/.test(l)).map(l => { const i = l.indexOf('='); return [l.slice(0, i).trim(), l.slice(i + 1).trim()] }))
const { chromium } = await import(pathToFileURL(path.join(extras, 'GtsApiTests/node_modules/playwright/index.mjs')).href)
const base = process.argv[2] || 'http://modx.pl'
const pagePath = process.argv[3] || 'proizvodstvo1/gtscraft-naryad.html?smena_id=3193&naryad_id=4&filial_id=1'
let fail = 0
const check = (ok, msg) => { console.log((ok ? 'OK   ' : 'FAIL ') + msg); if (!ok) fail++ }
const browser = await chromium.launch()
const ctx = await browser.newContext({ viewport: { width: 1600, height: 900 } })
const page = await ctx.newPage()
await page.goto(base + '/manager/')
await page.fill('input[name="username"]', env.AI_USERNAME); await page.fill('input[name="password"]', env.AI_PASSWORD)
await page.locator('button[type="submit"], input[type="submit"]').first().click()
await page.waitForSelector('input[name="username"]', { state: 'detached', timeout: 20000 })
await page.goto(base + '/' + pagePath, { waitUntil: 'load', timeout: 60000 })
await page.waitForSelector('.print-button-wrapper', { timeout: 60000 })
await page.waitForTimeout(4000)
// меню принтеров кнопки над фильтрами страницы — первая кнопка
const wrap = page.locator('.print-button-wrapper').first()
await wrap.locator('button:has(.pi-chevron-down)').first().click()
await page.waitForSelector('.print-menu .printer-item', { timeout: 15000 })
const item = page.locator('.print-menu .printer-item', { has: page.locator('.printer-short-name', { hasText: /^html$/ }) })
check(await item.count() === 1, 'в списке принтеров есть html')
await item.first().click()
await page.keyboard.press('Escape').catch(() => {})
const [popup] = await Promise.all([
  ctx.waitForEvent('page', { timeout: 30000 }),
  wrap.locator('button:has(.pi-print), button:has-text("html")').first().click(),
])
await popup.waitForLoadState('load')
const url = popup.url()
check(url.startsWith('blob:'), 'открылась вкладка с формой: ' + url.slice(0, 40))
const html = await popup.content()
check(/@page\s*\{[^}]*size:\s*A4/.test(html), 'в форме лист @page A4')
check(await popup.locator('table.gts-print-table').count() > 0, 'таблица свёрстана под лист (gts-print-table)')
await browser.close()
console.log(fail ? `FAIL: ${fail}` : 'всё OK')
process.exit(fail ? 1 : 0)
