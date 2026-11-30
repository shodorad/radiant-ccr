"use client";

import { useEffect } from "react";

/** Swaps the header to its solid style once the page has scrolled past the hero film. */
export function HeaderState() {
  useEffect(() => {
    const header = document.querySelector<HTMLElement>(".hdr-home");
    const hero = document.querySelector<HTMLElement>(".vhero");
    if (!header) {
      return;
    }
    const tick = () => {
      const solid = !hero || header.getBoundingClientRect().bottom >= hero.getBoundingClientRect().bottom - 2;
      header.classList.toggle("is-solid", solid);
    };
    tick();
    window.addEventListener("scroll", tick, { passive: true });
    window.addEventListener("resize", tick);
    return () => {
      window.removeEventListener("scroll", tick);
      window.removeEventListener("resize", tick);
    };
  }, []);
  return null;
}
