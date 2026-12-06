import { describe, it, expect } from "vitest";
import {
  firstLink,
  isBulk,
  itemLink,
  listText,
  noteLine,
} from "../src/item-links";

describe("item links", () => {
  it("takes the first http(s) link anywhere in the text", () => {
    expect(firstLink("Milch https://rewe.de/milch bio")).toBe(
      "https://rewe.de/milch",
    );
    expect(firstLink("a https://one.de b https://two.de")).toBe(
      "https://one.de",
    );
    expect(firstLink("HTTP://Example.org")).toBe("HTTP://Example.org");
    expect(firstLink("Milch")).toBeNull();
  });
  it("ends a link at whitespace without trailing punctuation", () => {
    expect(firstLink("siehe https://a.de/x.")).toBe("https://a.de/x");
    expect(firstLink("(https://a.de/x)")).toBe("https://a.de/x");
    expect(firstLink("https://de.wikipedia.org/wiki/Milch_(Getränk)")).toBe(
      "https://de.wikipedia.org/wiki/Milch_(Getränk)",
    );
    expect(firstLink("https://a.de/?a=1,2&b=3;")).toBe(
      "https://a.de/?a=1,2&b=3",
    );
  });
  it("ignores other schemes", () => {
    expect(firstLink("javascript:alert(1)")).toBeNull();
    expect(firstLink("ftp://a.de")).toBeNull();
    expect(firstLink("https://")).toBeNull();
    expect(firstLink("https://.")).toBeNull();
  });
  it("hides all links in lists", () => {
    expect(listText("Milch https://a.de mehr https://b.de")).toBe("Milch mehr");
    expect(listText("Milch")).toBe("Milch");
    expect(listText("")).toBe("");
  });
  it("prefers the note link and hides links in note lines", () => {
    expect(itemLink("x https://t.de", "y https://n.de")).toBe("https://n.de");
    expect(itemLink("x https://t.de", "nur Text")).toBe("https://t.de");
    expect(itemLink("x", null)).toBeNull();
    expect(noteLine("2 Liter https://n.de\nmehr")).toBe("2 Liter");
    expect(noteLine("https://n.de\nblau")).toBe("blau");
    expect(noteLine("https://n.de")).toBeNull();
    expect(noteLine(null)).toBeNull();
  });
  it("detects bulk input outside links", () => {
    expect(isBulk("Milch, Brot")).toBe(true);
    expect(isBulk("Milch\nBrot")).toBe(true);
    expect(isBulk("Milch")).toBe(false);
    expect(isBulk("Milch, ")).toBe(false);
    expect(isBulk("Milch https://a.de/?a=1,2;b")).toBe(false);
    expect(isBulk("https://a.de/x, Käse")).toBe(true);
  });
  it("shows the host for a text of links only", () => {
    expect(listText("https://www.rewe.de/produkte/123")).toBe("rewe.de");
    expect(listText("https://user@Shop.Example.org:8443/x https://b.de")).toBe(
      "shop.example.org",
    );
    expect(listText("http://[::1]:8080/")).toBe("::1");
  });
});
