// SPDX-License-Identifier: AGPL-3.0-or-later
"use strict";
(() => {
  // src/plan/plan.ts
  var freshId = () => Math.random().toString(36).slice(2, 12).padEnd(4, "0");
  var within = (value, most) => Math.min(Math.max(Math.round(value), 0), most);
  function nextName(before, taken) {
    const digits = /\d*$/u.exec(before)?.[0] ?? "";
    const word = before.slice(0, before.length - digits.length);
    let count = Number(digits);
    let found = before;
    while (taken.has(found)) {
      count += 1;
      found = word + String(count).padStart(digits.length, "0");
    }
    return found;
  }
  function move(plan, from, right, down) {
    for (const old of from) {
      const place = plan.places.find(({ id }) => id === old.id);
      if (place !== void 0) {
        place.x = within(old.x + right, plan.width);
        place.y = within(old.y + down, plan.height);
      }
    }
  }
  function freeTop(plan, right, down) {
    const tops = [0, ...plan.places.map(({ y, height }) => y + height / 2)].sort((one, other) => one - other);
    const free = tops.find(
      (top) => top + down <= plan.height && !plan.places.some(
        ({ x, y, width, height }) => x - width / 2 < right && y + height / 2 > top && y - height / 2 < top + down
      )
    );
    return free ?? 0;
  }
  function addBlock(plan, like, { first, rows, columns, gap }) {
    const taken = new Set(plan.places.map((place) => place.name));
    const added = [];
    const top = freeTop(plan, columns * (like.width + gap), rows * (like.height + gap));
    let called = first;
    for (let at = 0; at < rows * columns; at += 1) {
      called = nextName(called, taken);
      taken.add(called);
      const x = gap + like.width / 2 + at % columns * (like.width + gap);
      const y = top + gap + like.height / 2 + Math.floor(at / columns) * (like.height + gap);
      added.push({ ...like, id: freshId(), name: called, x: within(x, plan.width), y: within(y, plan.height) });
    }
    plan.places.push(...added);
    return added;
  }
  function copy(plan, places, aside) {
    const taken = new Set(plan.places.map((place) => place.name));
    const added = places.map((place) => {
      const called = nextName(place.name, taken);
      taken.add(called);
      return { ...place, id: freshId(), name: called };
    });
    plan.places.push(...added);
    move(plan, structuredClone(added), aside, aside);
    return added;
  }

  // src/admin/editor.ts
  var ARROWS = /* @__PURE__ */ new Map([
    ["ArrowLeft", [-1, 0]],
    ["ArrowRight", [1, 0]],
    ["ArrowUp", [0, -1]],
    ["ArrowDown", [0, 1]]
  ]);
  var part = (length, whole) => `${String(length / whole * 100)}%`;
  function entered(box) {
    if (box.type === "checkbox") {
      return box.checked;
    }
    return box.type === "number" ? Math.max(Number(box.value), Number(box.min)) : box.value;
  }
  var Editor = class {
    constructor(root, store, canvas) {
      this.root = root;
      this.store = store;
      this.canvas = canvas;
      this.plan = JSON.parse(store.value);
      this.names = new Map(Object.entries(JSON.parse(root.dataset.seatmapEditor ?? "{}")));
      canvas.addEventListener("pointerdown", (press) => {
        this.press(press);
      });
      document.addEventListener("pointermove", (pointer) => {
        this.pull(pointer);
      });
      document.addEventListener("pointerup", () => {
        this.drag = null;
      });
      canvas.addEventListener("click", (click) => {
        if (click.detail === 0) {
          this.choose(this.placeAt(click), click.shiftKey);
        }
      });
      canvas.addEventListener("keydown", (key) => {
        this.key(key);
      });
      root.addEventListener("change", ({ target }) => {
        this.edit(target);
      });
      root.addEventListener("click", ({ target }) => {
        this.act(target instanceof Element ? target.closest("[data-seatmap-do]") : null);
      });
      const product = this.field("product");
      if (product !== null) {
        window.jQuery(product).on("change", () => {
          this.pickProduct(product);
        });
      }
      window.addEventListener("beforeunload", (leaving) => {
        if (this.changed) {
          leaving.preventDefault();
        }
      });
      root.closest("form")?.addEventListener("submit", () => {
        this.changed = false;
      });
      this.draw();
      this.fill();
    }
    root;
    store;
    canvas;
    plan;
    names;
    buttons = /* @__PURE__ */ new Map();
    chosen = /* @__PURE__ */ new Set();
    drag = null;
    changed = false;
    field(what) {
      return this.root.querySelector(`[data-seatmap-field="${what}"]`);
    }
    setting(what) {
      return this.root.querySelector(`[data-seatmap-setting="${what}"]`)?.value ?? "";
    }
    /** Whole numbers from 1. */
    count(what) {
      return Math.max(1, Math.round(Number(this.setting(what))));
    }
    selected() {
      return this.plan.places.filter(({ id }) => this.chosen.has(id));
    }
    placeAt({ target }) {
      return target instanceof Element ? target.closest("[data-place]")?.dataset.place ?? "" : "";
    }
    choose(id, more) {
      if (!more) {
        this.chosen = new Set(id === "" ? [] : [id]);
      } else if (!this.chosen.delete(id) && id !== "") {
        this.chosen.add(id);
      }
      this.draw();
      this.fill();
    }
    press(press) {
      const id = this.placeAt(press);
      if (press.shiftKey || !this.chosen.has(id)) {
        this.choose(id, press.shiftKey);
      }
      this.drag = this.chosen.has(id) ? { x: press.clientX, y: press.clientY, from: structuredClone(this.selected()) } : null;
    }
    pull(pointer) {
      if (this.drag === null) {
        return;
      }
      const grid = this.count("grid");
      const scale = this.plan.width / this.canvas.getBoundingClientRect().width / grid;
      const right = Math.round((pointer.clientX - this.drag.x) * scale) * grid;
      const down = Math.round((pointer.clientY - this.drag.y) * scale) * grid;
      move(this.plan, this.drag.from, right, down);
      this.save();
    }
    key(key) {
      const arrow = ARROWS.get(key.key);
      if (arrow !== void 0 && this.chosen.size > 0) {
        key.preventDefault();
        const grid = this.count("grid");
        move(this.plan, structuredClone(this.selected()), arrow[0] * grid, arrow[1] * grid);
        this.save();
      } else if (key.key === "Delete") {
        this.remove();
      }
    }
    edit(target) {
      if (!(target instanceof HTMLInputElement)) {
        return;
      }
      const { seatmapField: property, seatmapSize: size } = target.dataset;
      if (property !== void 0) {
        for (const place of this.selected()) {
          Object.assign(place, { [property]: entered(target) });
        }
      } else if (size === "width" || size === "height") {
        this.plan[size] = Math.max(1, Number(target.value));
      } else {
        return;
      }
      this.save();
    }
    pickProduct(field) {
      const id = Number(field.value);
      if (field instanceof HTMLSelectElement) {
        this.names.set(String(id), field.selectedOptions[0]?.text ?? "");
      }
      for (const place of this.selected()) {
        place.product = id;
      }
      this.save();
    }
    act(button) {
      switch (button?.dataset.seatmapDo ?? "") {
        case "add":
          this.add();
          break;
        case "copy":
          this.take(copy(this.plan, this.selected(), this.count("grid")));
          break;
        case "remove":
          this.remove();
          break;
        case "picture":
          this.pickPicture(button?.textContent ?? "");
          break;
        case "bare":
          this.plan.picture = 0;
          this.canvas.style.backgroundImage = "";
          this.save();
          break;
        default:
      }
    }
    add() {
      const size = Math.max(1, Math.round(this.plan.width / 20));
      const like = this.selected().at(-1) ?? {
        id: "",
        name: "",
        x: 0,
        y: 0,
        width: size,
        height: size,
        round: false,
        turned: 0,
        product: 0,
        section: ""
      };
      const block = {
        first: this.setting("first"),
        rows: this.count("rows"),
        columns: this.count("columns"),
        gap: Math.max(0, Number(this.setting("gap")))
      };
      this.take(addBlock(this.plan, like, block));
    }
    remove() {
      this.plan.places = this.plan.places.filter(({ id }) => !this.chosen.has(id));
      this.take([]);
    }
    take(places) {
      this.chosen = new Set(places.map(({ id }) => id));
      this.save();
      this.fill();
    }
    pickPicture(title) {
      const library = window.wp.media({ title, library: { type: "image" }, multiple: false });
      library.on("select", () => {
        const picture = library.state().get("selection").first();
        this.plan.picture = Number(picture.get("id"));
        this.plan.height = Math.max(
          1,
          Math.round(this.plan.width * Number(picture.get("height")) / Number(picture.get("width")))
        );
        this.canvas.style.backgroundImage = `url("${String(picture.get("url"))}")`;
        const height = this.root.querySelector('[data-seatmap-size="height"]');
        if (height !== null) {
          height.value = String(this.plan.height);
        }
        this.save();
      });
      library.open();
    }
    save() {
      this.store.value = JSON.stringify(this.plan);
      this.changed = true;
      this.draw();
    }
    draw() {
      this.canvas.style.aspectRatio = `${String(this.plan.width)}/${String(this.plan.height)}`;
      for (const [id, button] of this.buttons) {
        if (!this.plan.places.some((place) => place.id === id)) {
          button.remove();
          this.buttons.delete(id);
        }
      }
      for (const place of this.plan.places) {
        this.drawPlace(place, this.buttons.get(place.id) ?? this.addButton(place.id));
      }
    }
    addButton(id) {
      const button = document.createElement("button");
      button.type = "button";
      button.dataset.place = id;
      this.buttons.set(id, button);
      this.canvas.append(button);
      return button;
    }
    drawPlace(place, button) {
      const { plan } = this;
      button.className = `seatmap-place seatmap-${place.product > 0 ? "free" : "other"}${place.round ? " seatmap-round" : ""}`;
      button.textContent = place.name;
      button.title = [place.name, place.section, this.names.get(String(place.product)) ?? ""].filter((text) => text !== "").join(", ");
      button.setAttribute("aria-pressed", String(this.chosen.has(place.id)));
      const letters = Math.min(place.height * 0.5, place.width * 1.5 / Math.max(1, place.name.length));
      Object.assign(button.style, {
        left: part(place.x - place.width / 2, plan.width),
        top: part(place.y - place.height / 2, plan.height),
        width: part(place.width, plan.width),
        height: part(place.height, plan.height),
        fontSize: `${String(letters / plan.width * 100)}cqw`,
        transform: `rotate(${String(place.turned)}deg)`
      });
    }
    /** The one product of a place; without any, the box says that it isn't for sale. */
    offer(box, id) {
      box.replaceChildren();
      const known = this.names.get(id);
      if (known !== void 0) {
        const option = document.createElement("option");
        option.value = id;
        option.textContent = known;
        box.append(option);
        box.value = id;
      }
    }
    /** The boxes show the first place that is chosen; a change goes to all of them. */
    fill() {
      const places = this.selected();
      const [place] = places;
      const values = place === void 0 ? {} : { ...place };
      for (const box of this.root.querySelectorAll("[data-seatmap-field]")) {
        const property = box.dataset.seatmapField ?? "";
        box.disabled = place === void 0 || property === "name" && places.length > 1;
        const value = values[property] ?? "";
        if (box instanceof HTMLSelectElement) {
          this.offer(box, String(value));
          window.jQuery(box).trigger("change.select2");
        } else if (box.type === "checkbox") {
          box.checked = value === true;
        } else {
          box.value = String(value);
        }
      }
    }
  };
  for (const root of document.querySelectorAll("[data-seatmap-editor]")) {
    const store = root.querySelector("textarea");
    const canvas = root.querySelector("[data-seatmap-canvas]");
    if (store !== null && canvas !== null) {
      new Editor(root, store, canvas);
    }
  }
})();
