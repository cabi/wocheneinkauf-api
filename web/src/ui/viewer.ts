import type { Controller } from "../controller";
import type { SessionImages } from "../image-cache";
import { el, button, dialog, text } from "./dom";
export async function viewer(
  c: Controller,
  images: SessionImages,
  name: string,
) {
  const d = dialog(c, text(c, "photo"));
  d.node.classList.add("viewer");
  d.node.addEventListener("close", () => images.release(name, "full"), {
    once: true,
  });
  const stage = el("div", "image-stage");
  const img = el("img", "full-photo");
  img.alt = text(c, "photo");
  stage.append(img);
  d.body.append(stage);
  let scale = 1,
    x = 0,
    y = 0;
  const points = new Map<number, { x: number; y: number }>();
  let distance = 0;
  const paint = () =>
    (img.style.transform = `translate(${x}px,${y}px) scale(${scale})`);
  const zoom = (value: number) => {
    scale = Math.max(1, Math.min(5, value));
    if (scale === 1) x = y = 0;
    paint();
  };
  d.actions.append(
    button("−", () => zoom(scale - 0.5)),
    button("+", () => zoom(scale + 0.5)),
    button(text(c, "close"), d.close),
  );
  d.actions.children[0].setAttribute("aria-label", text(c, "zoomOut"));
  d.actions.children[1].setAttribute("aria-label", text(c, "zoomIn"));
  stage.addEventListener("dblclick", () => zoom(scale === 1 ? 2 : 1));
  stage.addEventListener("pointerdown", (e) => {
    points.set(e.pointerId, { x: e.clientX, y: e.clientY });
    stage.setPointerCapture(e.pointerId);
    distance = 0;
  });
  stage.addEventListener("pointermove", (e) => {
    const old = points.get(e.pointerId);
    if (!old) return;
    points.set(e.pointerId, { x: e.clientX, y: e.clientY });
    if (points.size === 2) {
      const [a, b] = [...points.values()];
      const next = Math.hypot(a.x - b.x, a.y - b.y);
      if (distance) zoom((scale * next) / distance);
      distance = next;
    } else if (scale > 1) {
      x += e.clientX - old.x;
      y += e.clientY - old.y;
      paint();
    }
  });
  const end = (e: PointerEvent) => {
    points.delete(e.pointerId);
    distance = 0;
  };
  stage.addEventListener("pointerup", end);
  stage.addEventListener("pointercancel", end);
  d.node.addEventListener("keydown", (e) => {
    if (e.key === "+") zoom(scale + 0.5);
    if (e.key === "-") zoom(scale - 0.5);
  });
  try {
    const url = await images.get(name, "full", c.signal);
    if (d.node.isConnected) img.src = url;
  } catch {
    if (d.node.isConnected)
      stage.replaceChildren(el("p", "error", text(c, "photo_missing")));
  }
}
