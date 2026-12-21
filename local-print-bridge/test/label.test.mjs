import assert from 'node:assert/strict'
import { test } from 'node:test'
import { buildLabelHtml } from '../src/label.mjs'

test('label prints only the eight-digit prefix and preserves leading zeros', () => {
  const html = buildLabelHtml([{ card_prefix: '00123456' }])
  assert.ok(html.includes('0012 3456'))
  assert.ok(html.includes('@page{size:30mm 15mm'))
  assert.ok(!html.includes('secret-code'))
  assert.ok(!html.includes('兑换码'))
})

test('legacy secret payloads and malformed prefix payloads cannot be printed', () => {
  for (const payload of [{ public_code: '123456789012', secret_code: 'SECRET' }, { card_prefix: '1234567' }, { card_prefix: '12345678', secret_code: '00112233' }]) {
    assert.throws(() => buildLabelHtml([payload]), /八位/)
  }
})

test('A4 output retains the same prefix-only content', () => {
  const html = buildLabelHtml([{ card_prefix: '00000001' }], true)
  assert.ok(html.includes('@page{size:A4'))
  assert.ok(html.includes('0000 0001'))
})
