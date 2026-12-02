// gitHubApiProxyMap.js
//
// The GitHub API proxy flow map: an SVG drawn by github-api-proxy
// (calling host → user agent → GitHub endpoint) for the selected range,
// inlined so its hover tooltips work. It is drawn inside a shadow root, so
// the SVG's own <style> applies to the map only, never to the dashboard. It
// follows the dashboard theme and is reloaded with the rest of the section
// (every minute and on range change).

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

// CSS that could load or run something: url(), expression(), javascript:,
// any at-rule but @media, or any escape (which can spell @import in disguise).
const ACTIVE_CSS = /\\|url\s*\(|expression\s*\(|javascript:|@(?!media\b)/i;

// Sizing for the map inside its shadow root (page styles do not reach it).
const SHADOW_STYLE =
  ":host{display:block}svg{display:block;width:100%;height:auto;min-width:720px;max-width:1200px;margin:0 auto}";

/**
 * Whether CSS text could load or run something.
 *
 * @param {string} css - CSS text.
 * @returns {boolean}
 */
export function isActiveCss(css) {
  return ACTIVE_CSS.test(css);
}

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
  if (!root) {
    return null;
  }

  if (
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

  for (const style of Array.from(root.getElementsByTagName("style"))) {
    if (isActiveCss(style.textContent)) {
      style.remove();
    }
  }

  for (const element of [root, ...root.querySelectorAll("*")]) {
    for (const attribute of Array.from(element.attributes)) {
      const name = attribute.name;
      if (
        BLOCKED_ATTRIBUTE.test(name) ||
        (name === "style" && isActiveCss(attribute.value))
      ) {
        element.removeAttribute(name);
      }
    }
  }

  // Scale to the section's width (SHADOW_STYLE), keeping the viewBox's aspect ratio.
  root.removeAttribute("width");
  root.removeAttribute("height");
  root.setAttribute("preserveAspectRatio", "xMidYMin meet");

  return root;
}

/**
 * The dashboard's current theme.
 *
 * @returns {"light"|"dark"}
 */
function currentTheme() {
  return document.documentElement.dataset.bsTheme === "light"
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
   * The map's shadow root and message line inside the container, created
   * on first use.
   *
   * @param {HTMLElement} container - The section's map container.
   * @returns {{shadow: ShadowRoot, message: HTMLElement}}
   */
  parts(container) {
    if (!this.shadow || !container.contains(this.message)) {
      const host = document.createElement("div");
      this.message = document.createElement("div");
      this.message.className = "small text-warning";
      this.message.hidden = true;
      container.replaceChildren(host, this.message);
      this.shadow = host.attachShadow({ mode: "open" });
    }

    const parts = { shadow: this.shadow, message: this.message };
    return parts;
  }

  /**
   * Records a newly selected range and drops any answer still pending for
   * the old one, so neither a late answer nor a theme reload before the
   * section's next load can draw the deselected range.
   *
   * @param {string} range - The newly selected range key.
   */
  invalidate(range) {
    this.range = range;
    this.sequence++;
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
      // eslint-disable-next-line compat/compat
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

      const { shadow, message } = this.parts(container);
      const style = document.createElement("style");
      style.textContent = SHADOW_STYLE;
      shadow.replaceChildren(style, document.importNode(svg, true));
      message.hidden = true;
    } catch (error) {
      if (sequence !== this.sequence) {
        return;
      }

      console.warn("Failed to load the GitHub API proxy flow map:", error);
      // Keep the last map drawn; say so only when there is nothing to show.
      const { shadow, message } = this.parts(container);
      if (!shadow.querySelector("svg")) {
        message.textContent =
          "GitHub API proxy flow map unavailable - retrying every minute.";
        message.hidden = false;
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
        // load() handles its own failures, so nothing is left to await.
        void this.load(this.range);
      }
    });
    this.observer.observe(document.documentElement, {
      attributes: true,
      attributeFilter: ["data-bs-theme"],
    });
  }
}
