// gitHubApiProxyMap.js
//
// The GitHub API proxy flow map: an SVG drawn by github-api-proxy
// (calling host → user agent → GitHub endpoint) for the selected range,
// inlined so its hover tooltips work. It follows the dashboard theme and is
// reloaded with the rest of the section (every minute and on range change).

import { API_ENDPOINTS } from "./constants.js";

const SVG_NS = "http://www.w3.org/2000/svg";

// Elements and attributes an inlined SVG must never carry. The proxy emits
// none of them (and escapes every label), but the page does not rely on that.
const BLOCKED_ELEMENTS = [
  "script",
  "foreignObject",
  "iframe",
  "object",
  "embed",
  "a",
  "use",
  "image",
];
const BLOCKED_ATTRIBUTE = /^(?:on|href$|xlink:href$|src$)/i;

/**
 * Parses an SVG document and returns its root, stripped of anything active,
 * or null when the text is not a well-formed SVG.
 *
 * @param {string} text - SVG document.
 * @returns {SVGSVGElement|null}
 */
export function sanitiseSvg(text) {
  const doc = new DOMParser().parseFromString(text, "image/svg+xml");
  const root = doc.documentElement;
  if (
    !root ||
    root.namespaceURI !== SVG_NS ||
    root.localName !== "svg" ||
    doc.getElementsByTagName("parsererror").length
  ) {
    return null;
  }

  for (const name of BLOCKED_ELEMENTS) {
    // Array.from: the collection is live, so removing while iterating it would skip elements.
    for (const element of Array.from(root.getElementsByTagName(name))) {
      element.remove();
    }
  }

  for (const element of [root, ...root.querySelectorAll("*")]) {
    for (const attribute of Array.from(element.attributes)) {
      if (BLOCKED_ATTRIBUTE.test(attribute.name)) {
        element.removeAttribute(attribute.name);
      }
    }
  }

  // Scale to the section's width, keeping the aspect ratio from the viewBox.
  root.removeAttribute("width");
  root.removeAttribute("height");
  root.setAttribute("preserveAspectRatio", "xMidYMin meet");
  root.style.width = "100%";
  root.style.height = "auto";
  root.style.display = "block";

  return root;
}

/**
 * The dashboard's current theme.
 *
 * @returns {"light"|"dark"}
 */
function currentTheme() {
  return document.documentElement.getAttribute("data-bs-theme") === "light"
    ? "light"
    : "dark";
}

export class GitHubApiProxyMap {
  /**
   * @param {string} elementId - Container of the map.
   */
  constructor(elementId) {
    this.elementId = elementId;
    this.range = null;
    this.sequence = 0;
    this.observer = null;
  }

  /**
   * Loads (or reloads) the map for a range; does nothing on pages without
   * the section. A late answer for an older request is dropped.
   *
   * @param {string} range - A key of GITHUB_API_PROXY_RANGES.
   */
  async load(range) {
    const container = document.getElementById(this.elementId);
    if (!container) {
      return;
    }

    this.range = range;
    this.watchTheme();
    const sequence = ++this.sequence;
    const theme = currentTheme();
    const url = `${API_ENDPOINTS.GITHUB_API_PROXY_MAP}?range=${encodeURIComponent(range)}&theme=${theme}`;
    container.setAttribute("aria-busy", "true");

    try {
      const response = await fetch(url, {
        credentials: "same-origin",
        headers: { Accept: "image/svg+xml" },
      });
      if (sequence !== this.sequence) {
        return;
      }

      if (!response.ok) {
        throw new Error(`HTTP ${response.status}`);
      }

      const svg = sanitiseSvg(await response.text());
      if (sequence !== this.sequence) {
        return;
      }

      if (!svg) {
        throw new Error("not an SVG document");
      }

      container.replaceChildren(document.importNode(svg, true));
    } catch (error) {
      if (sequence !== this.sequence) {
        return;
      }

      console.warn("Failed to load the GitHub API proxy flow map:", error);
      // Keep the last map drawn; say so only when there is nothing to show.
      if (!container.querySelector("svg")) {
        const message = document.createElement("div");
        message.className = "small text-warning";
        message.textContent =
          "GitHub API proxy flow map unavailable - retrying every minute.";
        container.replaceChildren(message);
      }
    } finally {
      if (sequence === this.sequence) {
        container.removeAttribute("aria-busy");
      }
    }
  }

  /**
   * Redraws the map in the new colours when the dashboard theme is toggled.
   */
  watchTheme() {
    if (this.observer) {
      return;
    }

    this.observer = new MutationObserver(() => {
      if (this.range) {
        this.load(this.range);
      }
    });
    this.observer.observe(document.documentElement, {
      attributes: true,
      attributeFilter: ["data-bs-theme"],
    });
  }
}
