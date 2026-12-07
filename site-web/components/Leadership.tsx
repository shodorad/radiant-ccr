"use client";

import { useState, type CSSProperties } from "react";
import { LEADER_GROUPS } from "@/lib/chrome";
import type { Leader } from "@/lib/cms";

/** Three groups of leaders; arrows and dots change the group on show. It never advances by itself. */
export function Leadership({ heading, text, leaders }: { heading: string; text: string; leaders: Leader[] }) {
  const groups = LEADER_GROUPS.map((group) => ({ ...group, people: leaders.filter((l) => l.group === group.id) })).filter((g) => g.people.length);
  const [index, setIndex] = useState(0);
  if (!groups.length) {
    return null;
  }
  const current = Math.min(index, groups.length - 1);
  const go = (step: number) => setIndex((current + step + groups.length) % groups.length);

  return (
    <section className="sec band-w lead" id="leadership" aria-labelledby="lead-h">
      <div className="wrap lead-wrap">
        <div className="lead-copy">
          <span className="eyebrow dot">Leadership</span>
          <h2 id="lead-h">{heading}</h2>
          {text && <p>{text}</p>}
          <div className="lead-rosters">
            {groups.map((group, i) => (
              <ul className={`lead-roster${i === current ? " is-on" : ""}`} aria-label={group.title} aria-hidden={i !== current} key={group.id}>
                {group.people.map((person) => (
                  <li key={person.ccrKey} data-ccr-key={person.ccrKey} data-ccr-revision={person.ccrRevision}>
                    <b>{person.name}</b>
                    <span>{person.jobTitle}</span>
                  </li>
                ))}
              </ul>
            ))}
          </div>
        </div>
        <div className="lead-stage lead-car" role="region" aria-roledescription="carousel" aria-label="Leadership groups">
          <div className="lead-comp">
            {groups.map((group, i) => (
              <div
                className={`lead-slide${i === current ? " is-on" : ""}`}
                role="group"
                aria-roledescription="slide"
                aria-label={`${i + 1} of ${groups.length}: ${group.title}`}
                aria-hidden={i !== current}
                key={group.id}
              >
                {/* eslint-disable-next-line @next/next/no-img-element */}
                {group.backdrop && <img className="lead-r" src={group.backdrop} alt="" aria-hidden="true" />}
                <div className={`lead-fig${group.flat ? " lead-flat" : ""}`} style={{ "--hf": group.hf, "--ar": group.ar } as CSSProperties}>
                  {/* eslint-disable-next-line @next/next/no-img-element */}
                  <img src={group.photo} alt={`${group.title}: ${group.people.map((p) => p.name).join(", ")}`} />
                </div>
              </div>
            ))}
          </div>
          <div className="lead-ctl">
            <p className="lead-gname" aria-live="polite">
              <span className="lead-gnum">
                {current + 1} / {groups.length}
              </span>{" "}
              <span className="lead-gt">{groups[current].title}</span>
            </p>
            <div className="lead-dots">
              {groups.map((group, i) => (
                <button type="button" className="lead-dot" aria-label={`Show ${group.title}`} aria-current={i === current ? "true" : undefined} onClick={() => setIndex(i)} key={group.id} />
              ))}
            </div>
            <div className="lead-arrows">
              <button type="button" className="lead-arr lead-prev" aria-label="Previous leadership group" onClick={() => go(-1)}>
                <svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true">
                  <path d="M15 5l-7 7 7 7" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" />
                </svg>
              </button>
              <button type="button" className="lead-arr lead-next" aria-label="Next leadership group" onClick={() => go(1)}>
                <svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true">
                  <path d="M9 5l7 7-7 7" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" />
                </svg>
              </button>
            </div>
          </div>
        </div>
      </div>
    </section>
  );
}
