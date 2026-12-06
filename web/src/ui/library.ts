import type { Controller } from "../controller";
import type { SessionImages } from "../image-cache";
import { el, button, dialog, text, formDialog, confirmation } from "./dom";
import { viewer } from "./viewer";
export function library(c: Controller, images: SessionImages) {
  const d = dialog(c, text(c, "library"));
  d.node.classList.add("wide");
  const draw = () => {
    d.body.replaceChildren();
    if (!c.data?.photos.length)
      d.body.append(el("p", "muted", text(c, "libraryEmpty")));
    for (const photo of c.data?.photos ?? []) {
      const img = el("img", "library-image");
      img.alt = photo.label;
      void images.get(photo.name, "thumb", c.signal).then(
        (url) => {
          if (img.isConnected) img.src = url;
        },
        () => {
          img.alt = text(c, "photo_missing");
        },
      );
      const view = button(
        "",
        () => viewer(c, images, photo.name),
        "image-button",
      );
      view.setAttribute("aria-label", photo.label);
      view.append(img);
      const rename = () => {
        const f = formDialog(
          c,
          text(c, "renamePhoto"),
          text(c, "caption"),
          photo.label,
          (label) => c.renamePhoto(photo, label),
        );
        f.d.body.prepend(el("p", "muted", text(c, "renamePhotoHint")));
      };
      d.body.append(
        el(
          "article",
          "library-card",
          view,
          el("strong", "", photo.label),
          el(
            "div",
            "row wrap",
            button(
              text(c, "reuse"),
              async () => {
                if (await c.reuse(photo)) d.close();
              },
              "button primary",
            ),
            button(text(c, "edit"), rename, "button subtle"),
            button(
              text(c, "forgetPhoto"),
              () =>
                confirmation(
                  c,
                  text(c, "forgetPhoto"),
                  text(c, "forgetBody"),
                  () => c.forgetPhoto(photo),
                ),
              "button subtle",
            ),
          ),
        ),
      );
    }
  };
  const unsub = c.subscribe(draw);
  d.node.addEventListener("close", unsub, { once: true });
  d.actions.append(button(text(c, "close"), d.close));
  draw();
}
