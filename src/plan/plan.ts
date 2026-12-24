// SPDX-License-Identifier: AGPL-3.0-or-later
/** A plan as `Plan::stored()` writes it, and what the editor does to it without touching the page. */

export interface Place {
	id: string
	name: string
	x: number
	y: number
	width: number
	height: number
	round: boolean
	turned: number
	product: number
	section: string
}

export interface Plan {
	width: number
	height: number
	picture: number
	places: Place[]
}

interface Block {
	first: string
	rows: number
	columns: number
	gap: number
}

/** Sales point at it, so it must never be one that was on the plan before. */
const freshId = (): string => Math.random().toString(36).slice(2, 12).padEnd(4, '0')

const within = (value: number, most: number): number => Math.min(Math.max(Math.round(value), 0), most)

/** B09 comes before B10; a name without a number gets one. */
export function nextName(before: string, taken: Set<string>): string {
	const digits = /\d*$/u.exec(before)?.[0] ?? ''
	const word = before.slice(0, before.length - digits.length)
	let count = Number(digits)
	let found = before
	while (taken.has(found)) {
		count += 1
		found = word + String(count).padStart(digits.length, '0')
	}
	return found
}

/** To a new spot, counted from where each place was when the move began. */
export function move(plan: Plan, from: Place[], right: number, down: number): void {
	for (const old of from) {
		const place = plan.places.find(({ id }) => id === old.id)
		if (place !== undefined) {
			place.x = within(old.x + right, plan.width)
			place.y = within(old.y + down, plan.height)
		}
	}
}

/** The highest spot at the left where a block covers nothing that is there; the top when there is no such spot. */
function freeTop(plan: Plan, right: number, down: number): number {
	const tops = [0, ...plan.places.map(({ y, height }) => y + height / 2)].sort((one, other) => one - other)
	const free = tops.find(
		(top) =>
			top + down <= plan.height &&
			!plan.places.some(
				({ x, y, width, height }) => x - width / 2 < right && y + height / 2 > top && y - height / 2 < top + down,
			),
	)
	return free ?? 0
}

/** New places in rows, all like one that is there, numbered along the rows. Returns them. */
export function addBlock(plan: Plan, like: Place, { first, rows, columns, gap }: Block): Place[] {
	const taken = new Set(plan.places.map((place) => place.name))
	const added: Place[] = []
	const top = freeTop(plan, columns * (like.width + gap), rows * (like.height + gap))
	let called = first
	for (let at = 0; at < rows * columns; at += 1) {
		called = nextName(called, taken)
		taken.add(called)
		const x = gap + like.width / 2 + (at % columns) * (like.width + gap)
		const y = top + gap + like.height / 2 + Math.floor(at / columns) * (like.height + gap)
		added.push({ ...like, id: freshId(), name: called, x: within(x, plan.width), y: within(y, plan.height) })
	}
	plan.places.push(...added)
	return added
}

/** The same places again, a little to the side. Returns them. */
export function copy(plan: Plan, places: Place[], aside: number): Place[] {
	const taken = new Set(plan.places.map((place) => place.name))
	const added = places.map((place) => {
		const called = nextName(place.name, taken)
		taken.add(called)
		return { ...place, id: freshId(), name: called }
	})
	plan.places.push(...added)
	move(plan, structuredClone(added), aside, aside)
	return added
}
