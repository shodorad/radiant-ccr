/* eslint-disable @next/next/no-img-element */
import { Suspense } from "react";
import { HeaderState } from "@/components/HeaderState";
import { IndexPanel, type IndexGroup } from "@/components/IndexPanel";
import { Leadership } from "@/components/Leadership";
import { ASK_PROMPTS, MARKET_PHOTOS, NAV, SOLUTION_SHOTS, USE_CASE_FUNCTIONS } from "@/lib/chrome";
import { getHomePage, type HomePage } from "@/lib/cms";

// The home page. Layout and chrome are the designer's; every word of content
// comes from the website CMS at request time, so a publish shows on refresh.
export default function Page({ searchParams }: PageProps<"/">) {
  return (
    <Suspense fallback={null}>
      <Home searchParams={searchParams} />
    </Suspense>
  );
}

async function Home({ searchParams }: { searchParams: PageProps<"/">["searchParams"] }) {
  const showNotes = (await searchParams).notes !== undefined;
  let page: HomePage | null;
  try {
    page = await getHomePage();
  } catch (error) {
    return <Empty title="The website CMS is not answering." detail={error instanceof Error ? error.message : String(error)} />;
  }
  if (!page) {
    return <Empty title="No home page is published yet." detail="Run the radiant-digital-home prompt in Claude Desktop, or demo-bridge/rehearse.mjs, then refresh." />;
  }

  const indexGroups: IndexGroup[] = [
    ...page.markets.items.map((market) => ({
      title: market.name,
      items: market.segments.map((segment) => ({ key: `${market.ccrKey}:${segment}`, name: segment, description: "", image: MARKET_PHOTOS[market.ccrKey]?.src })),
    })),
    { title: "Enablers", items: page.enablers.items.map((s) => ({ key: s.ccrKey, name: s.name, description: s.summary })) },
    { title: "Solutions", items: page.solutions.items.map((s) => ({ key: s.ccrKey, name: s.name, description: s.placeholder ? "Description to come." : s.summary, image: SOLUTION_SHOTS[s.ccrKey]?.src })) },
  ].filter((group) => group.items.length);

  return (
    <div className="site" id="home" data-ccr-key={page.ccrKey} data-ccr-revision={page.ccrRevision}>
      <title>{page.metaTitle}</title>
      <meta name="description" content={page.metaDescription} />

      <HeaderState />
      <header className="hdr band-w hdr-home">
        <div className="wrap">
          <a href="#top" aria-label="Radiant, home">
            <img className="logo-img logo-dk" src="/assets/c7bfa8c4f682.png" alt="Radiant" width={612} height={112} />
            <img className="logo-img logo-lt" src="/assets/d9f566a5b03b.png" alt="" width={612} height={112} />
          </a>
          <ul className="mnav" aria-label="Main">
            {NAV.map((item) => (
              <li key={item.href}>
                <a href={item.href}>{item.label}</a>
              </li>
            ))}
            <li>
              <a className="btn btn-p btn-sm" href="#contact-home">
                Talk to us <Arrow />
              </a>
            </li>
          </ul>
        </div>
      </header>

      <main id="top">
        <section className="vhero" aria-labelledby="h1">
          <video className="vh-film" autoPlay muted loop playsInline poster="/assets/990efacbf9bf.webp" aria-hidden="true">
            <source src="/assets/5a9a4f665ba5.webm" type="video/webm" />
          </video>
          <div className="vh-veil" aria-hidden="true" />
          <div className="wrap vh-in">
            <div className="vh-mid">
              <span className="eyebrow vh-eye">{page.eyebrow}</span>
              <h1 id="h1">{page.headline}</h1>
              {/* The ask panel is front end only and static in this build. */}
              <form className="ask vh-ask cv" autoComplete="off" action="#top">
                <label className="sr-only" htmlFor="ask-q">
                  Ask what we&apos;ve already built
                </label>
                <div className="ask-row">
                  <span className="cv-ic" aria-hidden="true">
                    <svg viewBox="0 0 24 24" aria-hidden="true">
                      <path d="M20.5 11.5a8 8 0 0 1-11.7 7.1L4 20l1.3-4.4A8 8 0 1 1 20.5 11.5z" />
                      <circle cx="8.6" cy="11.6" r=".9" className="f" />
                      <circle cx="12.5" cy="11.6" r=".9" className="f" />
                      <circle cx="16.4" cy="11.6" r=".9" className="f" />
                    </svg>
                  </span>
                  <input className="ask-q" id="ask-q" name="q" type="text" placeholder="Describe the problem you're working on" />
                  <button className="ask-go" type="button" aria-label="Ask">
                    <svg viewBox="0 0 24 24" aria-hidden="true">
                      <path d="M5 12h13M13 6l6 6-6 6" />
                    </svg>
                  </button>
                </div>
                <div className="cv-pills" role="group" aria-label="Or start with one of these">
                  {ASK_PROMPTS.map((prompt) => (
                    <button className="cv-pill" type="button" style={{ "--pc": prompt.color } as React.CSSProperties} key={prompt.label}>
                      <span>{prompt.label}</span>
                      <b className="cv-chev" aria-hidden="true">
                        ›
                      </b>
                    </button>
                  ))}
                </div>
              </form>
            </div>
          </div>
        </section>

        {page.clients.length > 0 && (
          <section className="sec tight tb-band" id="trusted" aria-label="Clients">
            <div className="wrap">
              <div className="clients tb-rv">
                <span className="eyebrow tb-l">Trusted by</span>
                <ul className="mq-list tb-logos" role="list">
                  {page.clients.map((client) => (
                    <li key={client}>{client}</li>
                  ))}
                </ul>
              </div>
            </div>
          </section>
        )}

        <section className="sec band-w" id="ex" aria-labelledby="ex-h">
          <div className="wrap">
            <div className="sec-head">
              <span className="eyebrow dot">Everything we do</span>
              <h2 id="ex-h">{page.summaryLine}</h2>
            </div>
            <IndexPanel groups={indexGroups} />
          </div>
        </section>

        {page.stat && (
          <section className="sec band-w" id="proof" aria-label="Proof">
            <div className="wrap">
              <div className="dark">
                {page.stat.qualifier && <span className="eyebrow">{page.stat.qualifier}</span>}
                <div className="dark-grid">
                  <div style={{ display: "grid", gap: 28 }}>
                    <div className="bignum">
                      <span className="tnum">{page.stat.value}</span>
                    </div>
                    <h2 style={{ fontSize: "clamp(32px,3.4vw,44px)", lineHeight: 1.08 }}>{page.stat.label}</h2>
                    <div>
                      <a className="btn btn-w" href={page.stat.sourceUrl}>
                        Read the source <Arrow />
                      </a>
                    </div>
                  </div>
                  <figure className="photo dark-photo">
                    <div className="px" style={{ "--ar": "4/5" } as React.CSSProperties}>
                      <img src="/assets/96eca436fb30.webp" alt="A network engineer points at a data screen in an operations centre" />
                    </div>
                  </figure>
                </div>
              </div>
            </div>
          </section>
        )}

        {page.solutions.items.length > 0 && (
          <section className="sec" id="solutions" aria-labelledby="sol-h">
            <div className="wrap">
              <div className="sec-head">
                <span className="eyebrow dot">Solutions</span>
                <h2 id="sol-h">{page.solutions.heading}</h2>
                {page.solutions.text && <p>{page.solutions.text}</p>}
              </div>
              <div className="sol-grid">
                {page.solutions.items.map((solution) => {
                  const shot = SOLUTION_SHOTS[solution.ccrKey];
                  return (
                    <a
                      className={`card sol${shot?.big ? " big" : ""}`}
                      href={solution.linkTarget || "#contact-home"}
                      key={solution.ccrKey}
                      data-ccr-key={solution.ccrKey}
                      data-ccr-revision={solution.ccrRevision}
                    >
                      <div className="shot">
                        {shot && <img className={shot.top ? "top" : undefined} src={shot.src} alt={shot.alt} loading="lazy" />}
                        {shot?.placeholderScreen && <span className="ph-tag">Placeholder screen</span>}
                      </div>
                      <div className="body">
                        <h3>{solution.name}</h3>
                        {solution.placeholder ? <p className="out tbd">One-line description to come.</p> : <p className="out">{solution.summary}</p>}
                      </div>
                      <div className="gate">
                        <span>{solution.linkLabel || `Explore ${solution.name}`}</span>
                        <i aria-hidden="true">→</i>
                      </div>
                    </a>
                  );
                })}
              </div>
              {page.enablers.items.length > 0 && (
                <div className="sol-team">
                  <span>{page.enablers.line}</span>
                  <ul>
                    {page.enablers.items.map((service) => (
                      <li key={service.ccrKey} data-ccr-key={service.ccrKey} data-ccr-revision={service.ccrRevision}>
                        {service.name}
                      </li>
                    ))}
                  </ul>
                </div>
              )}
            </div>
          </section>
        )}

        {page.markets.items.length > 0 && (
          <section className="sec band-w" id="markets" aria-labelledby="mk-h">
            <div className="wrap">
              <div className="sec-head">
                <span className="eyebrow dot">Where we work</span>
                <h2 id="mk-h">{page.markets.heading}</h2>
                {page.markets.text && <p>{page.markets.text}</p>}
              </div>
              <div className="mk-row">
                {page.markets.items.map((market) => {
                  const photo = MARKET_PHOTOS[market.ccrKey];
                  const count = page.useCases.items.filter((u) => u.market === market.name).length;
                  return (
                    <a className="mk-tile" href="#lib" key={market.ccrKey} data-ccr-key={market.ccrKey} data-ccr-revision={market.ccrRevision}>
                      <div className="mk-ph">{photo && <img src={photo.src} alt={photo.alt} loading="lazy" />}</div>
                      <div className="mk-cap">
                        <h3>{market.name}</h3>
                        {count > 0 && (
                          <span className="mk-n">
                            {count} use case{count === 1 ? "" : "s"}
                          </span>
                        )}
                      </div>
                    </a>
                  );
                })}
              </div>
            </div>
          </section>
        )}

        {page.useCases.heading && (
          <section className="sec" id="lib" aria-labelledby="lib-h">
            <div className="wrap">
              <div className="sec-head">
                <span className="eyebrow dot">Use-case library</span>
                <h2 id="lib-h">{page.useCases.heading}</h2>
                {page.useCases.text && <p>{page.useCases.text}</p>}
              </div>
              <div className="lib-bar">
                <div className="chips" role="group" aria-label="Filter by industry">
                  <button className="chip" type="button" aria-pressed="true">
                    All
                  </button>
                  {page.markets.items.map((market) => (
                    <button className="chip" type="button" aria-pressed="false" key={market.ccrKey}>
                      {market.name}
                    </button>
                  ))}
                </div>
                <div className="chips" role="group" aria-label="Filter by function">
                  <span className="lbl">Function</span>
                  <button className="chip" type="button" aria-pressed="true">
                    All
                  </button>
                  {USE_CASE_FUNCTIONS.map((fn) => (
                    <button className="chip" type="button" aria-pressed="false" key={fn}>
                      {fn}
                    </button>
                  ))}
                </div>
              </div>
              {page.useCases.items.length > 0 ? (
                <div className="cards" id="lib-cards">
                  {page.useCases.items.map((useCase) => (
                    <a className="card" href="#lib" key={useCase.ccrKey} data-ccr-key={useCase.ccrKey} data-ccr-revision={useCase.ccrRevision}>
                      <div className="body">
                        <div className="tags">{useCase.market}</div>
                        <h3>{useCase.name}</h3>
                        {useCase.summary && <p className="out">{useCase.summary}</p>}
                      </div>
                      <div className="gate">
                        <span>Request the brief</span>
                        <i aria-hidden="true">→</i>
                      </div>
                    </a>
                  ))}
                </div>
              ) : (
                <p className="lib-empty" id="lib-empty">
                  No use cases match that yet. Clear a filter to see the rest.
                </p>
              )}
            </div>
          </section>
        )}

        <Leadership heading={page.leadership.heading} text={page.leadership.text} leaders={page.leadership.leaders} />

        {page.careers.heading && (
          <section className="sec band-w" id="careers" aria-label="Careers">
            <div className="wrap">
              <div className="dark">
                <div className="careers-grid">
                  <div className="txt">
                    <span className="eyebrow">Careers</span>
                    <h2 className="big">{page.careers.heading}</h2>
                    {page.careers.text && <p>{page.careers.text}</p>}
                    <a className="btn btn-p" href="#careers">
                      See open roles <Arrow />
                    </a>
                  </div>
                  <figure className="photo">
                    <div className="px">
                      <img src="/assets/a1fa86813ab0.webp" alt="Two engineers pair-programming at a curved monitor" loading="lazy" />
                    </div>
                  </figure>
                </div>
              </div>
            </div>
          </section>
        )}
      </main>

      <footer className="ftr" id="contact-home">
        <div className="wrap">
          <div className="top">
            <div style={{ display: "grid", gap: 24, alignContent: "start" }}>
              <p className="big">{page.closing}</p>
              <div>
                <a className="btn btn-p" href="#contact-home">
                  Talk to us <Arrow />
                </a>
              </div>
            </div>
            <div className="cols">
              {page.markets.items.map((market) => (
                <div key={market.ccrKey}>
                  <h4>
                    <a href="#markets">{market.name}</a>
                  </h4>
                  <ul>
                    {market.segments.map((segment) => (
                      <li key={segment}>{segment}</li>
                    ))}
                  </ul>
                </div>
              ))}
              <div>
                <h4>Company</h4>
                <ul>
                  <li>
                    <a href="#lib">Use cases</a>
                  </li>
                  <li>
                    <a href="#careers">Careers</a>
                  </li>
                  <li>Contact</li>
                </ul>
              </div>
            </div>
          </div>
          <div className="base">
            <span>{page.address}</span>
            <span>radiant.digital</span>
          </div>
        </div>
      </footer>

      {showNotes && <Notes page={page} />}
    </div>
  );
}

function Arrow() {
  return (
    <span className="arr" aria-hidden="true">
      →
    </span>
  );
}

function Empty({ title, detail }: { title: string; detail: string }) {
  return (
    <main className="ccr-empty">
      <h1 style={{ fontSize: 28, marginBottom: 12 }}>{title}</h1>
      <p>{detail}</p>
    </main>
  );
}

/** Review notes, shown with ?notes=1: what was left out and why, and where each line came from. */
function Notes({ page }: { page: HomePage }) {
  const items = [
    ...page.solutions.items.map((x) => ({ field: `solution: ${x.name}`, ccrKey: x.ccrKey, ccrRevision: String(x.ccrRevision) })),
    ...page.enablers.items.map((x) => ({ field: `service: ${x.name}`, ccrKey: x.ccrKey, ccrRevision: String(x.ccrRevision) })),
    ...page.markets.items.map((x) => ({ field: `market: ${x.name}`, ccrKey: x.ccrKey, ccrRevision: String(x.ccrRevision) })),
    ...page.leadership.leaders.map((x) => ({ field: `leader: ${x.name}`, ccrKey: x.ccrKey, ccrRevision: String(x.ccrRevision) })),
  ];
  return (
    <aside className="ccr-notes" aria-label="Review notes">
      <h2>Review notes (not part of the page)</h2>
      <p>
        Generated from <code>{page.ccrKey}</code> revision {page.ccrRevision}. Published {page.changed}.
      </p>
      {page.omitted.length > 0 && (
        <>
          <h3>Left out, and why</h3>
          <ul>
            {page.omitted.map((o) => (
              <li key={o.section}>
                <code>{o.section}</code>: {o.reason}
              </li>
            ))}
          </ul>
        </>
      )}
      {page.notes && (
        <>
          <h3>Notes from the publish</h3>
          <p>{page.notes}</p>
        </>
      )}
      <h3>Where each item came from</h3>
      <table>
        <thead>
          <tr>
            <th>On the page</th>
            <th>CCR record</th>
            <th>Revision</th>
          </tr>
        </thead>
        <tbody>
          {[...page.sources, ...items].map((s) => (
            <tr key={`${s.field}-${s.ccrKey}`}>
              <td>{s.field}</td>
              <td>
                <code>{s.ccrKey}</code>
              </td>
              <td>{s.ccrRevision}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </aside>
  );
}
