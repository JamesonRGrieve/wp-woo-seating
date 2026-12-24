// SPDX-License-Identifier: AGPL-3.0-or-later
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { Plan } from '../plan/plan'

const like = { x: 100, y: 100, width: 20, height: 10, round: false, turned: 0, product: 7, section: '' }
const start = {
	width: 1000,
	height: 500,
	picture: 3,
	places: [
		{ ...like, id: 'b1', name: 'B1' },
		{ ...like, id: 'b2', name: 'B2', x: 200, section: 'Hall A' },
		{ ...like, id: 'st', name: 'Stage', x: 300, product: 0, round: true, turned: 45 },
	],
}
const button = (what: string): string => `<button type="button" data-seatmap-do="${what}">${what}</button>`
const setting = (what: string, value: string): string => `<input data-seatmap-setting="${what}" value="${value}">`
const page = `<form><div data-seatmap-editor='{"7":"Booth"}'><textarea>${JSON.stringify(start)}</textarea>
	<input type="number" data-seatmap-size="width" value="1000"><input type="number" data-seatmap-size="height" value="500">
	${setting('grid', '10')}${setting('first', 'C1')}${setting('rows', '1')}${setting('columns', '2')}${setting('gap', '5')}
	${['picture', 'bare', 'add', 'copy', 'remove'].map(button).join('')}<div data-seatmap-canvas></div>
	<input type="text" data-seatmap-field="name"><input type="text" data-seatmap-field="section">
	<select data-seatmap-field="product"></select><input type="number" min="1" data-seatmap-field="width">
	<input type="number" min="0" data-seatmap-field="turned"><input type="checkbox" data-seatmap-field="round"></div></form>`

let productChanged: () => void = vi.fn()
const media = vi.fn<Window['wp']['media']>()

const find = (selector: string): HTMLInputElement => {
	const found = document.querySelector<HTMLInputElement>(selector)
	if (found === null) {
		throw new Error(`${selector} is not on the page`)
	}
	return found
}
const stored = (): Plan => JSON.parse(find('textarea').value) as Plan
const names = (): string[] => stored().places.map(({ name }) => name)
const chosen = (): (string | null)[] =>
	[...document.querySelectorAll('[aria-pressed="true"]')].map(({ textContent }) => textContent)
const act = (what: string): void => {
	find(`[data-seatmap-do="${what}"]`).click()
}
const pointer = (target: EventTarget, kind: string, more: PointerEventInit = {}): void => {
	target.dispatchEvent(new PointerEvent(kind, { bubbles: true, ...more }))
}
const press = (id: string, more: PointerEventInit = {}): void => {
	pointer(find(`[data-place="${id}"]`), 'pointerdown', more)
	pointer(document, 'pointerup')
}
const type = (selector: string, value: string): void => {
	const box = find(selector)
	box.value = value
	box.dispatchEvent(new Event('change', { bubbles: true }))
}
const key = (id: string, pressed: string): KeyboardEvent => {
	const event = new KeyboardEvent('keydown', { key: pressed, bubbles: true, cancelable: true })
	find(`[data-place="${id}"]`).dispatchEvent(event)
	return event
}
const pick = (id: string, name: string): void => {
	const option = document.createElement('option')
	option.value = id
	option.textContent = name
	find('select').replaceChildren(option)
	find('select').value = id
}
const leave = (): boolean => {
	const event = new Event('beforeunload', { cancelable: true })
	window.dispatchEvent(event)
	return event.defaultPrevented
}

describe('the editor of a plan', () => {
	const listen = vi.spyOn(window, 'addEventListener')

	// An editor listens as long as its page is open; here the next test is another page.
	afterEach(() => {
		for (const [kind, listener] of listen.mock.calls) {
			window.removeEventListener(kind, listener)
		}
		listen.mockClear()
	})

	beforeEach(async () => {
		document.body.innerHTML = page
		media.mockReset()
		window.wp = { media }
		window.jQuery = () => ({
			on: (_happened, listener) => {
				productChanged = listener
			},
			trigger: vi.fn(),
		})
		vi.resetModules()
		await import('../admin/editor')
		vi.spyOn(find('[data-seatmap-canvas]'), 'getBoundingClientRect').mockReturnValue(new DOMRect(0, 0, 500, 250))
	})

	it('draws every place where it is', () => {
		const booth = find('[data-place="b2"]')

		expect(booth.textContent).toBe('B2')
		expect(booth.title).toBe('B2, Hall A, Booth')
		expect(booth.style.left).toBe('19%')
		expect(booth.className).toBe('seatmap-place seatmap-free')
		expect(find('[data-place="st"]').className).toBe('seatmap-place seatmap-other seatmap-round')
		expect(find('[data-seatmap-field="name"]').disabled).toBe(true)
	})

	it('shows what is chosen and changes it', () => {
		press('b2')

		expect(chosen()).toStrictEqual(['B2'])
		expect(find('[data-seatmap-field="section"]').value).toBe('Hall A')
		expect(find('select').value).toBe('7')

		type('[data-seatmap-field="name"]', 'Corner')
		type('[data-seatmap-field="width"]', '-5')
		find('[data-seatmap-field="round"]').click()

		expect(stored().places[1]).toMatchObject({ name: 'Corner', width: 1, round: true, product: 7 })
		expect(find('[data-place="b2"]').textContent).toBe('Corner')
	})

	it('chooses several with Shift and changes them together', () => {
		press('b1')
		press('st', { shiftKey: true })

		expect(chosen()).toStrictEqual(['B1', 'Stage'])
		expect(find('[data-seatmap-field="name"]').disabled).toBe(true)

		type('[data-seatmap-field="turned"]', '90')
		press('st', { shiftKey: true })

		expect(chosen()).toStrictEqual(['B1'])
		expect(stored().places.map(({ turned }) => turned)).toStrictEqual([90, 0, 90])

		pointer(find('[data-seatmap-canvas]'), 'pointerdown', { shiftKey: true })
		expect(chosen()).toStrictEqual(['B1'])
		pointer(find('[data-seatmap-canvas]'), 'pointerdown')
		expect(chosen()).toStrictEqual([])
	})

	it('moves what is chosen with the pointer, along the grid', () => {
		pointer(document, 'pointermove', { clientX: 90, clientY: 90 })
		press('b1')
		press('b2', { shiftKey: true })
		pointer(find('[data-place="b1"]'), 'pointerdown', { clientX: 50, clientY: 50 })
		pointer(document, 'pointermove', { clientX: 61, clientY: 43 })
		pointer(document, 'pointerup')
		pointer(document, 'pointermove', { clientX: 400, clientY: 400 })

		expect(stored().places.map(({ x, y }) => [x, y])).toStrictEqual([
			[120, 90],
			[220, 90],
			[300, 100],
		])
	})

	it('works with the keyboard', () => {
		expect(key('b1', 'ArrowLeft').defaultPrevented).toBe(false)

		find('[data-place="b1"]').dispatchEvent(new MouseEvent('click', { bubbles: true, detail: 1 }))
		expect(chosen()).toStrictEqual([])
		find('[data-place="b1"]').dispatchEvent(new MouseEvent('click', { bubbles: true, detail: 0 }))
		expect(chosen()).toStrictEqual(['B1'])
		expect(key('b1', 'ArrowDown').defaultPrevented).toBe(true)
		key('b1', 'x')
		expect(stored().places[0]).toMatchObject({ x: 100, y: 110 })

		key('b1', 'Delete')
		expect(names()).toStrictEqual(['B2', 'Stage'])
		expect(document.querySelector('[data-place="b1"]')).toBeNull()
	})

	it('adds, copies and removes places', () => {
		act('add')
		expect(names()).toStrictEqual(['B1', 'B2', 'Stage', 'C1', 'C2'])
		expect(stored().places[3]).toMatchObject({ width: 50, product: 0 })
		expect(chosen()).toStrictEqual(['C1', 'C2'])

		press('b1')
		act('copy')
		expect(stored().places.at(-1)).toMatchObject({ name: 'B3', x: 110, y: 110, product: 7 })
		act('add')
		expect(stored().places.at(-1)).toMatchObject({ name: 'C4', width: 20 })
		act('remove')
		expect(names()).toStrictEqual(['B1', 'B2', 'Stage', 'C1', 'C2', 'B3'])
	})

	it('sells another product', () => {
		press('st')
		pick('9', 'Table')
		find('select').dispatchEvent(new Event('change', { bubbles: true }))
		expect(stored().places[2]).toMatchObject({ product: 0 })
		productChanged()

		expect(stored().places[2]).toMatchObject({ product: 9 })
		expect(find('[data-place="st"]').title).toBe('Stage, Table')

		find('select').replaceChildren()
		productChanged()
		expect(stored().places[2]).toMatchObject({ product: 0 })
	})

	it('has a size and a picture', () => {
		type('[data-seatmap-size="width"]', '400')
		expect(stored().width).toBe(400)
		type('[data-seatmap-setting="grid"]', '20')

		let select: () => void = vi.fn()
		const picture = { id: 12, url: 'https://example.com/hall.png', width: 800, height: 600 }
		media.mockReturnValue({
			on: (_happened, listener) => {
				select = listener
			},
			open: vi.fn(),
			state: () => ({ get: () => ({ first: () => ({ get: (wanted) => picture[wanted] }) }) }),
		})
		act('picture')
		select()

		expect(stored()).toMatchObject({ picture: 12, width: 400, height: 300 })
		expect(find('[data-seatmap-size="height"]').value).toBe('300')
		expect(find('[data-seatmap-canvas]').style.backgroundImage).toContain('hall.png')

		act('bare')
		expect(stored().picture).toBe(0)
		expect(find('[data-seatmap-canvas]').style.backgroundImage).toBe('')
	})

	it('warns before changes are lost, but not when they are saved', () => {
		press('b1')
		expect(leave()).toBe(false)
		key('b1', 'ArrowUp')
		expect(leave()).toBe(true)

		find('form').dispatchEvent(new Event('submit'))
		expect(leave()).toBe(false)
	})
})
