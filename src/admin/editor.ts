// SPDX-License-Identifier: AGPL-3.0-or-later
/** Draws a plan and changes it. All it hands to the server is the JSON in the text field, which `EditorPage` checks. */
import { addBlock, copy, move, type Place, type Plan } from '../plan/plan'

interface Picture {
	get: (part: 'height' | 'id' | 'url' | 'width') => number | string
}

interface Library {
	on: (happened: 'select', chosen: () => void) => void
	open: () => void
	state: () => { get: (part: 'selection') => { first: () => Picture } }
}

/** WooCommerce's box to search for a product is a jQuery one: it tells nobody else when it changes. */
interface Query {
	on: (happened: 'change', listener: () => void) => void
	trigger: (happened: 'change.select2') => void
}

declare global {
	interface Window {
		wp: { media: (options: { title: string; library: { type: 'image' }; multiple: false }) => Library }
		jQuery: (element: Element) => Query
	}
}

type Field = HTMLInputElement | HTMLSelectElement

interface Drag {
	x: number
	y: number
	from: Place[]
}

const ARROWS = new Map<string, readonly [number, number]>([
	['ArrowLeft', [-1, 0]],
	['ArrowRight', [1, 0]],
	['ArrowUp', [0, -1]],
	['ArrowDown', [0, 1]],
])

const part = (length: number, whole: number): string => `${String((length / whole) * 100)}%`

function entered(field: Field): boolean | number | string {
	if (field instanceof HTMLInputElement && field.type === 'checkbox') {
		return field.checked
	}
	return field instanceof HTMLSelectElement || field.type === 'number'
		? Math.max(Number(field.value), Number(field.getAttribute('min')))
		: field.value
}

class Editor {
	private readonly plan: Plan
	private readonly names: Map<string, string>
	private readonly buttons = new Map<string, HTMLButtonElement>()
	private chosen = new Set<string>()
	private drag: Drag | null = null
	private changed = false

	constructor(
		private readonly root: HTMLElement,
		private readonly store: HTMLTextAreaElement,
		private readonly canvas: HTMLElement,
	) {
		this.plan = JSON.parse(store.value) as Plan
		this.names = new Map(Object.entries(JSON.parse(root.dataset.seatmapEditor ?? '{}') as Record<string, string>))
		canvas.addEventListener('pointerdown', (press) => {
			this.press(press)
		})
		document.addEventListener('pointermove', (pointer) => {
			this.pull(pointer)
		})
		document.addEventListener('pointerup', () => {
			this.drag = null
		})
		canvas.addEventListener('click', (click) => {
			// Only from the keyboard: a mouse has already chosen when it went down.
			if (click.detail === 0) {
				this.choose(this.placeAt(click), click.shiftKey)
			}
		})
		canvas.addEventListener('keydown', (key) => {
			this.key(key)
		})
		root.addEventListener('change', ({ target }) => {
			this.edit(target)
		})
		root.addEventListener('click', ({ target }) => {
			this.act(target instanceof Element ? target.closest<HTMLElement>('[data-seatmap-do]') : null)
		})
		const product = this.field('product')
		if (product !== null) {
			window.jQuery(product).on('change', () => {
				this.pickProduct(product)
			})
		}
		window.addEventListener('beforeunload', (leaving) => {
			if (this.changed) {
				leaving.preventDefault()
			}
		})
		root.closest('form')?.addEventListener('submit', () => {
			this.changed = false
		})
		this.draw()
		this.fill()
	}

	private field(what: string): Field | null {
		return this.root.querySelector<Field>(`[data-seatmap-field="${what}"]`)
	}

	private setting(what: string): string {
		return this.root.querySelector<HTMLInputElement>(`[data-seatmap-setting="${what}"]`)?.value ?? ''
	}

	/** Whole numbers from 1. */
	private count(what: string): number {
		return Math.max(1, Math.round(Number(this.setting(what))))
	}

	private selected(): Place[] {
		return this.plan.places.filter(({ id }) => this.chosen.has(id))
	}

	private placeAt({ target }: Event): string {
		return target instanceof Element ? (target.closest<HTMLElement>('[data-place]')?.dataset.place ?? '') : ''
	}

	private choose(id: string, more: boolean): void {
		if (!more) {
			this.chosen = new Set(id === '' ? [] : [id])
		} else if (!this.chosen.delete(id) && id !== '') {
			this.chosen.add(id)
		}
		this.draw()
		this.fill()
	}

	private press(press: PointerEvent): void {
		const id = this.placeAt(press)
		// A place that is already chosen takes the others with it.
		if (press.shiftKey || !this.chosen.has(id)) {
			this.choose(id, press.shiftKey)
		}
		this.drag = this.chosen.has(id)
			? { x: press.clientX, y: press.clientY, from: structuredClone(this.selected()) }
			: null
	}

	private pull(pointer: PointerEvent): void {
		if (this.drag === null) {
			return
		}
		const grid = this.count('grid')
		const scale = this.plan.width / this.canvas.getBoundingClientRect().width / grid
		const right = Math.round((pointer.clientX - this.drag.x) * scale) * grid
		const down = Math.round((pointer.clientY - this.drag.y) * scale) * grid
		move(this.plan, this.drag.from, right, down)
		this.save()
	}

	private key(key: KeyboardEvent): void {
		const arrow = ARROWS.get(key.key)
		if (arrow !== undefined && this.chosen.size > 0) {
			key.preventDefault()
			const grid = this.count('grid')
			move(this.plan, structuredClone(this.selected()), arrow[0] * grid, arrow[1] * grid)
			this.save()
		} else if (key.key === 'Delete') {
			this.remove()
		}
	}

	private edit(target: EventTarget | null): void {
		if (!(target instanceof HTMLInputElement)) {
			return
		}
		const { seatmapField: property, seatmapSize: size } = target.dataset
		if (property !== undefined) {
			for (const place of this.selected()) {
				Object.assign(place, { [property]: entered(target) })
			}
		} else if (size === 'width' || size === 'height') {
			this.plan[size] = Math.max(1, Number(target.value))
		} else {
			return
		}
		this.save()
	}

	private pickProduct(field: Field): void {
		const id = Number(field.value)
		if (field instanceof HTMLSelectElement) {
			this.names.set(String(id), field.selectedOptions[0]?.text ?? '')
		}
		for (const place of this.selected()) {
			place.product = id
		}
		this.save()
	}

	private act(button: HTMLElement | null): void {
		switch (button?.dataset.seatmapDo ?? '') {
			case 'add':
				this.add()
				break
			case 'copy':
				this.take(copy(this.plan, this.selected(), this.count('grid')))
				break
			case 'remove':
				this.remove()
				break
			case 'picture':
				this.pickPicture(button?.textContent ?? '')
				break
			case 'bare':
				this.plan.picture = 0
				this.canvas.style.backgroundImage = ''
				this.save()
				break
			default:
		}
	}

	private add(): void {
		const size = Math.max(1, Math.round(this.plan.width / 20))
		const like = this.selected().at(-1) ?? {
			id: '',
			name: '',
			x: 0,
			y: 0,
			width: size,
			height: size,
			round: false,
			turned: 0,
			product: 0,
			section: '',
		}
		const block = {
			first: this.setting('first'),
			rows: this.count('rows'),
			columns: this.count('columns'),
			gap: Math.max(0, Number(this.setting('gap'))),
		}
		this.take(addBlock(this.plan, like, block))
	}

	private remove(): void {
		this.plan.places = this.plan.places.filter(({ id }) => !this.chosen.has(id))
		this.take([])
	}

	private take(places: Place[]): void {
		this.chosen = new Set(places.map(({ id }) => id))
		this.save()
		this.fill()
	}

	private pickPicture(title: string): void {
		const library = window.wp.media({ title, library: { type: 'image' }, multiple: false })
		library.on('select', () => {
			const picture = library.state().get('selection').first()
			this.plan.picture = Number(picture.get('id'))
			this.plan.height = Math.max(
				1,
				Math.round((this.plan.width * Number(picture.get('height'))) / Number(picture.get('width'))),
			)
			this.canvas.style.backgroundImage = `url("${String(picture.get('url'))}")`
			const height = this.root.querySelector<HTMLInputElement>('[data-seatmap-size="height"]')
			if (height !== null) {
				height.value = String(this.plan.height)
			}
			this.save()
		})
		library.open()
	}

	private save(): void {
		this.store.value = JSON.stringify(this.plan)
		this.changed = true
		this.draw()
	}

	private draw(): void {
		this.canvas.style.aspectRatio = `${String(this.plan.width)}/${String(this.plan.height)}`
		for (const [id, button] of this.buttons) {
			if (!this.plan.places.some((place) => place.id === id)) {
				button.remove()
				this.buttons.delete(id)
			}
		}
		for (const place of this.plan.places) {
			this.drawPlace(place, this.buttons.get(place.id) ?? this.addButton(place.id))
		}
	}

	private addButton(id: string): HTMLButtonElement {
		const button = document.createElement('button')
		button.type = 'button'
		button.dataset.place = id
		this.buttons.set(id, button)
		this.canvas.append(button)
		return button
	}

	private drawPlace(place: Place, button: HTMLButtonElement): void {
		const { plan } = this
		button.className = `seatmap-place seatmap-${place.product > 0 ? 'free' : 'other'}${place.round ? ' seatmap-round' : ''}`
		button.textContent = place.name
		button.title = [place.name, place.section, this.names.get(String(place.product)) ?? '']
			.filter((text) => text !== '')
			.join(', ')
		button.setAttribute('aria-pressed', String(this.chosen.has(place.id)))
		const letters = Math.min(place.height * 0.7, (place.width * 1.5) / Math.max(1, place.name.length))
		Object.assign(button.style, {
			left: part(place.x - place.width / 2, plan.width),
			top: part(place.y - place.height / 2, plan.height),
			width: part(place.width, plan.width),
			height: part(place.height, plan.height),
			fontSize: `${String((letters / plan.width) * 100)}cqw`,
			transform: `rotate(${String(place.turned)}deg)`,
		})
	}

	/** The one product of a place; without any, the box says that it isn't for sale. */
	private offer(box: HTMLSelectElement, id: string): void {
		box.replaceChildren()
		const known = this.names.get(id)
		if (known !== undefined) {
			const option = document.createElement('option')
			option.value = id
			option.textContent = known
			box.append(option)
			box.value = id
		}
	}

	/** The boxes show the first place that is chosen; a change goes to all of them. */
	private fill(): void {
		const places = this.selected()
		const [place] = places
		const values: Record<string, boolean | number | string> = place === undefined ? {} : { ...place }
		for (const box of this.root.querySelectorAll<Field>('[data-seatmap-field]')) {
			const property = box.dataset.seatmapField ?? ''
			// Two places with one name could not be told apart.
			box.disabled = place === undefined || (property === 'name' && places.length > 1)
			const value = values[property] ?? ''
			if (box instanceof HTMLSelectElement) {
				this.offer(box, String(value))
				window.jQuery(box).trigger('change.select2')
			} else if (box.type === 'checkbox') {
				box.checked = value === true
			} else {
				box.value = String(value)
			}
		}
	}
}

for (const root of document.querySelectorAll<HTMLElement>('[data-seatmap-editor]')) {
	const store = root.querySelector('textarea')
	const canvas = root.querySelector<HTMLElement>('[data-seatmap-canvas]')
	if (store !== null && canvas !== null) {
		new Editor(root, store, canvas)
	}
}
