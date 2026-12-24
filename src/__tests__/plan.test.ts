// SPDX-License-Identifier: AGPL-3.0-or-later
import { describe, expect, it } from 'vitest'
import { addBlock, copy, move, nextName, type Place, type Plan } from '../plan/plan'

const place = (more: Partial<Place> = {}): Place => ({
	id: 'b1',
	name: 'B1',
	x: 50,
	y: 50,
	width: 20,
	height: 10,
	round: false,
	turned: 0,
	product: 7,
	section: 'Hall A',
	...more,
})
const plan = (...places: Place[]): Plan => ({ width: 200, height: 100, picture: 0, places })

describe('the name of a new place', () => {
	it.each([
		['A1', [], 'A1'],
		['B09', ['B09'], 'B10'],
		['9', ['9', '10'], '11'],
		['Booth', ['Booth'], 'Booth1'],
		['', [''], '1'],
	])('after %j with %j taken is %j', (before, taken, after) => {
		expect(nextName(before, new Set(taken))).toBe(after)
	})
})

describe('a plan', () => {
	it('gets places in rows like the one that is there', () => {
		const drawn = plan(place({ name: 'A2' }))
		const added = addBlock(drawn, place(), { first: 'A1', rows: 2, columns: 2, gap: 5 })

		expect(added.map(({ name, x, y }) => [name, x, y])).toStrictEqual([
			['A1', 15, 10],
			['A3', 40, 10],
			['A4', 15, 25],
			['A5', 40, 25],
		])
		expect(added[0]).toMatchObject({ width: 20, height: 10, product: 7, section: 'Hall A' })
		expect(drawn.places).toHaveLength(5)
		expect(new Set(drawn.places.map(({ id }) => id)).size).toBe(5)
		expect(added.every(({ id }) => /^[a-z0-9-]{1,40}$/u.test(id))).toBe(true)
	})

	it('keeps every place on it', () => {
		const drawn = plan(place())
		move(drawn, [place(), place({ id: 'gone' })], 1000, -1000)

		expect(drawn.places).toStrictEqual([place({ x: 200, y: 0 })])
	})

	it('copies places a little to the side', () => {
		const drawn = plan(place(), place({ id: 'b2', name: 'B2' }))
		const added = copy(drawn, [place(), place({ id: 'b2', name: 'B2' })], 10)

		expect(added.map(({ name, x, y }) => [name, x, y])).toStrictEqual([
			['B3', 60, 60],
			['B4', 60, 60],
		])
		expect(drawn.places).toHaveLength(4)
	})
})
