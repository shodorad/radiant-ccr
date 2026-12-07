"use client";

import { useState } from "react";

export type IndexItem = { key: string; name: string; description: string; image?: string };
export type IndexGroup = { title: string; items: IndexItem[] };

/** "Everything we do": every market, enabler and solution on one list, with a preview of the line in focus. */
export function IndexPanel({ groups }: { groups: IndexGroup[] }) {
  const first = groups[0]?.items[0];
  const [active, setActive] = useState(first ? { group: groups[0].title, item: first } : null);

  return (
    <div className="index">
      <div id="idx-list">
        {groups.map((group) => (
          <div className="idx-group" key={group.title}>
            <h3>{group.title}</h3>
            <ul>
              {group.items.map((item) => (
                <li key={item.key}>
                  <a
                    className={`idx${active?.item.key === item.key ? " on" : ""}`}
                    href="#lib"
                    data-ccr-key={item.key}
                    onMouseEnter={() => setActive({ group: group.title, item })}
                    onFocus={() => setActive({ group: group.title, item })}
                  >
                    <span className="nm">{item.name}</span>
                    <span className="ct" aria-hidden="true">
                      <i>→</i>
                    </span>
                    {item.description && <span className="ds">{item.description}</span>}
                  </a>
                </li>
              ))}
            </ul>
          </div>
        ))}
      </div>
      {active && (
        <aside className="preview" aria-live="polite">
          <div className={`pv-img${active.item.image ? " pv-shot" : " pv-ill"}`}>
            {/* eslint-disable-next-line @next/next/no-img-element */}
            {active.item.image && <img src={active.item.image} alt="" />}
          </div>
          <div className="pv-t">
            <span className="eyebrow dot">{active.group}</span>
            <h3>{active.item.name}</h3>
            {active.item.description && <p>{active.item.description}</p>}
          </div>
        </aside>
      )}
    </div>
  );
}
