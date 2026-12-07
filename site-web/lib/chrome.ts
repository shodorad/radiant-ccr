// Site chrome: what the front end owns and the CCR does not. Navigation,
// button labels, images and the ask panel's prompts are design decisions,
// so they live here, keyed by CCR key where an image belongs to a record.

export const NAV = [
  { label: "What we do", href: "#ex" },
  { label: "Markets", href: "#markets" },
  { label: "Use cases", href: "#lib" },
  { label: "Careers", href: "#careers" },
];

export const ASK_PROMPTS = [
  { label: "What have you built for federal agencies?", color: "#91C46B" },
  { label: "Show me proof, not promises", color: "#7CCBDA" },
  { label: "What runs for state & local?", color: "#C9E7B1" },
  { label: "Who have you worked with?", color: "#A9CDEB" },
];

type Shot = { src: string; alt: string; big?: boolean; top?: boolean; placeholderScreen?: boolean };

export const SOLUTION_SHOTS: Record<string, Shot> = {
  "product_line.tracklynk-ai": { src: "/assets/ce4144387b8f.webp", alt: "Staff at a curved screen showing a live asset map", big: true, placeholderScreen: true },
  "product_line.cockpit-ai": { src: "/assets/0ea62bffb5c7.webp", alt: "A man at his desk asking a question on his laptop", big: true },
  "solution.ai-governance": { src: "/assets/f90134bc213c.webp", alt: "Two colleagues at a monitor showing AI requests, guardrail blocks and spend", placeholderScreen: true },
  "product.tracklynk-lite": { src: "/assets/99fba0e0a2ca.webp", alt: "A woman on a sofa checking a parked vehicle's status on her phone", top: true },
  "solution.rain": { src: "/assets/a7dfabe3fd1c.webp", alt: "A caseworker at a monitor showing a placeholder workspace", placeholderScreen: true },
};

export const MARKET_PHOTOS: Record<string, { src: string; alt: string }> = {
  "market.federal": { src: "/assets/8d624858d2ba.webp", alt: "A program office team reviewing case data at their desks" },
  "market.state-and-local": { src: "/assets/0e522f5c5cce.webp", alt: "Caseworkers helping a member of the public" },
  "market.education": { src: "/assets/2481aeb241b2.webp", alt: "Staff reviewing student and campus data together" },
  "market.commercial": { src: "/assets/28daddc698ab.webp", alt: "A commercial team reviewing results on a laptop" },
};

export const LEADER_GROUPS = [
  { id: "executive", title: "Executive Leaders", photo: "/assets/934bbfb44931.webp", backdrop: "/assets/426f7daccab6.webp", hf: 0.96, ar: 1.348, flat: false },
  { id: "senior", title: "Senior & Business Leaders", photo: "/assets/f99103489e29.webp", backdrop: null, hf: 0.98, ar: 1.4144, flat: true },
  { id: "practice", title: "Practice Leaders", photo: "/assets/72ca4ba9e2e3.webp", backdrop: null, hf: 0.855, ar: 1.7917, flat: true },
] as const;

export const USE_CASE_FUNCTIONS = ["AI & data", "Experience", "Cloud", "Product"];
