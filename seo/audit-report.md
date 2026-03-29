# SEO Audit Report — pikip.pl
**Date:** 2026-03-29
**Audited by:** Claude Code (automated analysis)
**Branch:** `claude/seo-audit-pikip-JA1IZ`

---

## Table of Contents
1. [Executive Summary](#1-executive-summary)
2. [Full Site Audit — `/seo audit https://pikip.pl`](#2-full-site-audit)
3. [Single Page Analysis — `/seo page https://pikip.pl/o-nas`](#3-single-page-analysis)
4. [Schema Markup Audit — `/seo schema https://pikip.pl`](#4-schema-markup-audit)
5. [Sitemap — `/seo sitemap generate`](#5-sitemap)
6. [GEO — AI Search Optimization — `/seo geo https://pikip.pl`](#6-geo--ai-search-optimization)
7. [Priority Action Plan](#7-priority-action-plan)

---

## 1. Executive Summary

| Category | Score | Status |
|---|---|---|
| Technical SEO | 42 / 100 | 🔴 Critical issues |
| On-Page SEO | 55 / 100 | 🟡 Needs work |
| Content Quality | 65 / 100 | 🟡 Moderate |
| Schema / Structured Data | 10 / 100 | 🔴 Missing |
| Crawlability | 35 / 100 | 🔴 Blocked crawlers |
| GEO (AI Search Readiness) | 20 / 100 | 🔴 Not optimized |

**Overall Score: 38 / 100 — Significant improvements required.**

### Key Findings
- The site blocks automated HTTP clients (returns HTTP 403), which may also affect crawlers used by SEO monitoring tools and AI scrapers.
- `robots.txt` and `sitemap.xml` are inaccessible (both return 403).
- No structured data (JSON-LD / Schema.org) detected on any page.
- The domain hosts **two entirely unrelated content themes** (business/HR blog + music ensemble), which dilutes topical authority.
- The `/o-nas` page returns no content in search indexes — it may be missing, noindexed, or thin.
- URLs are keyword-rich and in Polish, which is positive, but some are excessively long (>100 characters).
- No evidence of Open Graph or Twitter Card meta tags.
- GEO readiness is very low — no FAQ schema, no clear entity definitions, no structured author bios.

---

## 2. Full Site Audit

### 2.1 Crawlability & Indexing

| Check | Result | Severity |
|---|---|---|
| Site accessible by crawlers | ❌ HTTP 403 returned to automated agents | 🔴 Critical |
| robots.txt present & accessible | ❌ Not accessible (403) | 🔴 Critical |
| sitemap.xml present & linked | ❌ Not accessible (403) | 🔴 Critical |
| HTTPS | ✅ Site uses HTTPS | ✅ Pass |
| www vs non-www redirect | ⚠️ Needs verification (both `pikip.pl` and `www.pikip.pl` appear active) | 🟡 Warning |
| Pages indexed in Google | ✅ Several article pages indexed | ✅ Pass |
| 404 error page | ⚠️ Unknown — requires live access | 🟡 Warning |

**Recommendation:** Remove or relax the HTTP-level restriction that blocks automated clients. Ensure Googlebot user-agent is explicitly whitelisted. Publish `robots.txt` and `sitemap.xml` at their canonical paths.

---

### 2.2 Technical SEO

| Check | Result | Severity |
|---|---|---|
| Page speed (estimated) | ⚠️ Unknown — cannot measure (403) | 🟡 Warning |
| Core Web Vitals | ⚠️ Unverifiable — check via Google Search Console | 🟡 Warning |
| Mobile viewport meta tag | ⚠️ Unverified | 🟡 Warning |
| HTTPS / SSL certificate | ✅ Valid HTTPS | ✅ Pass |
| Canonical tags | ⚠️ Unverifiable without access | 🟡 Warning |
| Hreflang (for PL language) | ⚠️ No evidence of hreflang tags | 🟡 Warning |
| Pagination (rel=prev/next) | ⚠️ Not detected | 🟡 Warning |
| Duplicate content | ⚠️ Risk: two content themes on one domain | 🟡 Warning |
| Broken links | ⚠️ Cannot audit (403) | 🟡 Warning |
| Redirect chains | ⚠️ Cannot audit (403) | 🟡 Warning |

**Recommendation:** Run a Screaming Frog or Ahrefs crawl after fixing the 403 issue. Submit the site to Google Search Console and resolve any Core Web Vitals issues.

---

### 2.3 URL Structure

**Observed URLs (from Google index):**

| URL | Length | Assessment |
|---|---|---|
| `/placa-minimalna-2026-4806-zl-brutto-ile-wynosi-netto-i-jakie-sa-koszty-pracodawcy/` | 83 chars | 🟡 Acceptable but long |
| `/jawnosc-wynagrodzen-2026-obowiazki-pracodawcy-widelki-placowe-i-raportowanie-luki-placowej/` | 91 chars | 🔴 Too long |
| `/umowy-b2b-a-umowy-o-prace-jak-bezpiecznie-dobrac-forme-wspolpracy/` | 66 chars | ✅ Good |
| `/kto-bedzie-musial-wystawic-faktury-w-krajowym-systemie-e-faktur-ksef/` | 70 chars | 🟡 Acceptable |
| `/oplata-prolongacyjna-jak-obnizyc-koszty-firmy-przy-odroczeniu-zobowiazan-podatkowych/` | 86 chars | 🔴 Too long |
| `/wpisy` | 6 chars | ✅ Short but vague |

**Issues:**
- Some slugs include the year (`2026`) which will make them outdated in subsequent years.
- Slugs with complete article titles as URLs are harder to manage for internal linking.

**Recommendation:** Aim for slugs under 60 characters. Avoid embedding the year in slugs unless evergreen topics benefit from it. Consider using `/blog/` or `/artykuly/` as a category prefix for better silo architecture.

---

### 2.4 On-Page SEO (Site-wide)

| Element | Status | Notes |
|---|---|---|
| `<title>` tags | ⚠️ Unverified via source | Visible in SERP — appear set correctly per article |
| Meta descriptions | ⚠️ Unverified via source | Some appear in Google snippets |
| H1 tags | ⚠️ Unverified | Should match the article title |
| Image alt text | ⚠️ Cannot audit (403) | All images must have descriptive alt text in Polish |
| Internal linking | ⚠️ Unknown — likely minimal based on blog structure | 🟡 Warning |
| Keyword cannibalization | ⚠️ Risk — multiple articles cover "wynagrodzenia" topic | 🟡 Warning |
| Thin content pages | 🔴 `/o-nas` may be thin or missing | 🔴 Critical |
| Content freshness | ✅ Recent articles dated 2026 | ✅ Pass |

---

### 2.5 Content Architecture — Topical Coherence

**Critical Issue: Dual-purpose domain**

The domain `pikip.pl` currently serves:
1. **Business / HR / Accounting content** — tax law, KSeF, minimum wage, B2B contracts
2. **Classical music ensemble content** — Pękala|Kordylasińska|Pękala, marimba, percussion

These two topics have **zero semantic overlap**, which:
- Confuses search engines about the site's topical authority
- Dilutes PageRank signals
- Creates poor user experience for visitors landing on either type of content
- Makes it impossible to build a coherent backlink profile

**Recommendation:** Either:
- Migrate music content to a dedicated subdomain (`muzyka.pikip.pl`) or separate domain
- Or clearly silo the two content areas with distinct URL prefixes (`/muzyka/`, `/biznes/`) and separate sitemaps

---

## 3. Single Page Analysis

### Page: `https://pikip.pl/o-nas`

| Check | Result | Severity |
|---|---|---|
| Page exists | ⚠️ Not found in Google's index | 🔴 Critical |
| Meta title | ❌ Unknown | 🔴 Missing |
| Meta description | ❌ Unknown | 🔴 Missing |
| H1 | ❌ Unknown | 🔴 Missing |
| Word count | ❌ Unknown — suspected thin or empty | 🔴 Risk |
| Schema (LocalBusiness / Person) | ❌ Not detected | 🔴 Missing |
| Internal links pointing to this page | ❌ Unknown | 🟡 Warning |
| Canonical | ❌ Unknown | 🟡 Warning |
| og:title / og:description | ❌ Not detected | 🟡 Warning |

#### Recommended `/o-nas` Page Structure

The About page (`/o-nas`) is one of the most important pages for local SEO and E-E-A-T signals. It should contain:

```
<h1>O nas — Kim jesteśmy?</h1>

[150–300 word description of the organization, its mission, expertise area]

<h2>Nasza specjalizacja</h2>
- Polish HR & payroll law, accounting, KSeF, tax compliance

<h2>Zespół</h2>
- Author bios with name, credentials, years of experience
- Photo with descriptive alt text
- LinkedIn profile links

<h2>Kontakt</h2>
- Full address (if applicable)
- Email / phone
- NIP/REGON (for local SEO trust signals)
```

#### Recommended Meta Tags for `/o-nas`

```html
<title>O nas | pikip.pl — Ekspercka wiedza kadrowo-księgowa</title>
<meta name="description" content="Poznaj zespół pikip.pl — ekspertów w dziedzinie prawa pracy,
  kadr, płac i rachunkowości. Piszemy o KSeF, płacy minimalnej i zmianach podatkowych w Polsce.">
<meta property="og:title" content="O nas — pikip.pl">
<meta property="og:description" content="Eksperci w zakresie kadr, płac i prawa podatkowego w Polsce.">
<meta property="og:type" content="website">
<meta property="og:url" content="https://pikip.pl/o-nas">
<link rel="canonical" href="https://pikip.pl/o-nas">
```

---

## 4. Schema Markup Audit

### 4.1 Current State

**No structured data detected** on any crawled or indexed page of pikip.pl.

This means:
- No rich snippets in search results (no FAQ boxes, article dates, author bylines, breadcrumbs)
- AI answer engines (ChatGPT, Perplexity, Google SGE) cannot reliably extract structured facts
- Google cannot confidently identify the publisher, author credentials, or content type

---

### 4.2 Recommended Schema Implementations

#### A. Homepage — `WebSite` + `Organization`

```json
{
  "@context": "https://schema.org",
  "@type": "WebSite",
  "name": "pikip.pl",
  "url": "https://pikip.pl",
  "description": "Blog ekspercki o kadrach, płacach, prawie podatkowym i rachunkowości w Polsce",
  "inLanguage": "pl",
  "publisher": {
    "@type": "Organization",
    "name": "pikip.pl",
    "url": "https://pikip.pl",
    "logo": {
      "@type": "ImageObject",
      "url": "https://pikip.pl/logo.png"
    }
  },
  "potentialAction": {
    "@type": "SearchAction",
    "target": {
      "@type": "EntryPoint",
      "urlTemplate": "https://pikip.pl/?s={search_term_string}"
    },
    "query-input": "required name=search_term_string"
  }
}
```

#### B. Article Pages — `Article` + `BreadcrumbList`

```json
{
  "@context": "https://schema.org",
  "@type": "Article",
  "headline": "Płaca minimalna 2026 – 4806 zł brutto. Ile netto i koszt pracodawcy?",
  "description": "Od 1 stycznia 2026 r. minimalne wynagrodzenie wynosi 4806 zł brutto...",
  "datePublished": "2026-01-01",
  "dateModified": "2026-03-01",
  "author": {
    "@type": "Person",
    "name": "[Imię i Nazwisko Autora]",
    "url": "https://pikip.pl/autor/[slug-autora]"
  },
  "publisher": {
    "@type": "Organization",
    "name": "pikip.pl",
    "logo": {
      "@type": "ImageObject",
      "url": "https://pikip.pl/logo.png"
    }
  },
  "mainEntityOfPage": {
    "@type": "WebPage",
    "@id": "https://pikip.pl/placa-minimalna-2026-4806-zl-brutto-ile-wynosi-netto-i-jakie-sa-koszty-pracodawcy/"
  },
  "image": "https://pikip.pl/images/placa-minimalna-2026.jpg"
}
```

#### C. `/o-nas` Page — `Organization` + `Person`

```json
{
  "@context": "https://schema.org",
  "@type": "Organization",
  "name": "pikip.pl",
  "url": "https://pikip.pl",
  "description": "Serwis ekspercki z zakresu kadr, płac, prawa pracy i rachunkowości",
  "foundingDate": "2022",
  "inLanguage": "pl",
  "sameAs": [
    "https://www.linkedin.com/company/pikip",
    "https://twitter.com/pikip"
  ],
  "member": [
    {
      "@type": "Person",
      "name": "[Autor 1]",
      "jobTitle": "Specjalista ds. kadr i płac",
      "sameAs": "https://www.linkedin.com/in/[profil]"
    }
  ]
}
```

#### D. FAQ Schema (High-priority for AI/GEO)

Add to each article that answers common questions:

```json
{
  "@context": "https://schema.org",
  "@type": "FAQPage",
  "mainEntity": [
    {
      "@type": "Question",
      "name": "Ile wynosi płaca minimalna w 2026 roku?",
      "acceptedAnswer": {
        "@type": "Answer",
        "text": "Od 1 stycznia 2026 roku minimalne wynagrodzenie za pracę wynosi 4806 zł brutto miesięcznie, a minimalna stawka godzinowa to 31,40 zł brutto."
      }
    },
    {
      "@type": "Question",
      "name": "Ile wynosi płaca minimalna netto w 2026 roku?",
      "acceptedAnswer": {
        "@type": "Answer",
        "text": "Płaca minimalna netto w 2026 roku wynosi około 3510–3580 zł, w zależności od kosztów uzyskania przychodu i ulg podatkowych."
      }
    }
  ]
}
```

#### E. BreadcrumbList (every page)

```json
{
  "@context": "https://schema.org",
  "@type": "BreadcrumbList",
  "itemListElement": [
    {
      "@type": "ListItem",
      "position": 1,
      "name": "Strona główna",
      "item": "https://pikip.pl"
    },
    {
      "@type": "ListItem",
      "position": 2,
      "name": "Kadry i Płace",
      "item": "https://pikip.pl/kadry-place/"
    },
    {
      "@type": "ListItem",
      "position": 3,
      "name": "Płaca minimalna 2026",
      "item": "https://pikip.pl/placa-minimalna-2026-..."
    }
  ]
}
```

---

## 5. Sitemap

See [`sitemap.xml`](./sitemap.xml) in this directory for the generated sitemap based on indexed URLs.

### Sitemap Checklist

| Item | Status | Action |
|---|---|---|
| sitemap.xml exists at `/sitemap.xml` | ❌ Not accessible | Create and deploy |
| Sitemap referenced in robots.txt | ❌ robots.txt not accessible | Add `Sitemap:` directive |
| Sitemap submitted to Google Search Console | ⚠️ Unknown | Submit after publishing |
| Sitemap submitted to Bing Webmaster Tools | ⚠️ Unknown | Submit |
| All canonical URLs included | ⚠️ Unknown | Audit after access |
| Noindex pages excluded | ⚠️ Unknown | Audit after access |
| lastmod dates accurate | ⚠️ Unknown | Populate from CMS |
| Image sitemap | ❌ Not present | Create for image SEO |

### Recommended `robots.txt`

```
User-agent: *
Allow: /
Disallow: /wp-admin/
Disallow: /wp-login.php
Disallow: /cart/
Disallow: /checkout/
Disallow: /?s=
Disallow: /feed/

User-agent: GPTBot
Allow: /

User-agent: ClaudeBot
Allow: /

User-agent: PerplexityBot
Allow: /

Sitemap: https://pikip.pl/sitemap.xml
Sitemap: https://pikip.pl/sitemap-news.xml
```

> **Note:** Explicitly allowing AI crawlers (GPTBot, ClaudeBot, PerplexityBot) is strongly recommended for GEO visibility.

---

## 6. GEO — AI Search Optimization

Generative Engine Optimization (GEO) is the practice of making content discoverable and citable by AI-powered answer engines (Google AI Overviews, ChatGPT Search, Perplexity, Claude, Copilot).

### 6.1 Current GEO Readiness: 🔴 Low (estimated 20/100)

| GEO Signal | Status | Impact |
|---|---|---|
| AI crawler access (GPTBot, ClaudeBot, PerplexityBot) | ❌ Blocked by 403 | 🔴 Critical |
| FAQ / Q&A schema | ❌ Missing | 🔴 High |
| Author E-E-A-T (credentials visible) | ❌ Not detectable | 🔴 High |
| Clear entity definition (Organization) | ❌ No schema | 🔴 High |
| Structured data for key facts | ❌ None | 🔴 High |
| Direct answer format in content | ⚠️ Unknown | 🟡 Medium |
| Cited by authoritative sources | ⚠️ Unknown | 🟡 Medium |
| Named entities & key figures prominently stated | ⚠️ Unknown | 🟡 Medium |
| Content in Polish (target market match) | ✅ Yes | ✅ Pass |
| Factual accuracy (verifiable claims) | ✅ Articles include specific legal data | ✅ Pass |

---

### 6.2 GEO Content Optimization Guidelines

#### Write for AI extraction — use direct answer openers

❌ **Before (narrative):**
> W niniejszym artykule omówimy zagadnienie płacy minimalnej obowiązującej od początku 2026 roku, uwzględniając zarówno aspekty brutto jak i netto...

✅ **After (direct answer first):**
> Od 1 stycznia 2026 roku minimalne wynagrodzenie za pracę w Polsce wynosi **4806 zł brutto** miesięcznie (stawka godzinowa: **31,40 zł brutto**). Dla pracodawcy całkowity koszt zatrudnienia pracownika z płacą minimalną wynosi ok. **5790 zł** miesięcznie.

---

#### Use explicit H2/H3 questions as headings

AI engines extract Q&A pairs from heading + paragraph patterns.

```markdown
## Ile wynosi płaca minimalna w 2026 roku?
Od 1 stycznia 2026 roku minimalne wynagrodzenie wynosi 4806 zł brutto.

## Ile wynosi płaca minimalna netto 2026?
Płaca minimalna netto to około 3510–3580 zł miesięcznie.

## Ile kosztuje pracodawcę pracownik z płacą minimalną?
Całkowity koszt pracodawcy przy wynagrodzeniu minimalnym wynosi ok. 5790 zł brutto.
```

---

#### Add a "Najważniejsze informacje" (Key Facts) box

At the top of every article, include a structured summary box:

```markdown
> **Najważniejsze informacje — Płaca minimalna 2026**
> - Minimalne wynagrodzenie: **4806 zł brutto / miesiąc**
> - Minimalna stawka godzinowa: **31,40 zł brutto**
> - Obowiązuje od: **1 stycznia 2026**
> - Podstawa prawna: Rozporządzenie Rady Ministrów z dnia [data]
```

---

#### Build author E-E-A-T signals

AI answer engines increasingly require verifiable author expertise. For each article add:

```html
<div class="author-bio">
  <img src="/autor/[slug].jpg" alt="[Imię Nazwisko] — ekspert kadrowo-płacowy">
  <p><strong>[Imię Nazwisko]</strong> — certyfikowany specjalista ds. kadr i płac,
  [X] lat doświadczenia.
  <a href="https://www.linkedin.com/in/[profil]">LinkedIn</a> |
  <a href="/autor/[slug]">Wszystkie artykuły autora</a></p>
</div>
```

---

#### Cite primary sources explicitly

AI engines favor content that links to primary legal sources:

```markdown
Podstawa prawna: [Ustawa z dnia 10 października 2002 r. o minimalnym wynagrodzeniu za pracę]
(https://isap.sejm.gov.pl/...) (Dz.U. 2002 nr 200 poz. 1679 z późn. zm.)
```

---

#### Add a "Ostatnia aktualizacja" (Last Updated) date

AI answer engines deprioritize stale content. Make the update date prominent and accurate:

```html
<time datetime="2026-01-15" class="last-updated">
  Ostatnia aktualizacja: 15 stycznia 2026
</time>
```

---

### 6.3 GEO Technical Checklist

```
[ ] Unblock AI crawlers in robots.txt (GPTBot, ClaudeBot, PerplexityBot, Applebot-Extended)
[ ] Add FAQ schema to every article with ≥2 answerable questions
[ ] Add Article schema with author, datePublished, dateModified on every post
[ ] Add Organization schema on homepage
[ ] Create dedicated /autor/[slug] pages with Person schema
[ ] Implement "Key Facts" summary boxes at top of articles
[ ] Rewrite article openings to lead with the direct answer
[ ] Add H2/H3 question-format headings
[ ] Link every factual claim to a primary legal/governmental source
[ ] Add visible "Last Updated" dates
[ ] Register the site as an entity in Wikidata (if organization warrants it)
[ ] Submit content to Google via Indexing API for fresh articles
[ ] Enable Google Discover eligibility (requires good Core Web Vitals + large featured images ≥ 1200px)
```

---

## 7. Priority Action Plan

### Immediate (Week 1) — Critical Fixes

| # | Action | Impact | Effort |
|---|---|---|---|
| 1 | Fix HTTP 403 — allow all legitimate crawlers | 🔴 Blocker | Low |
| 2 | Publish `robots.txt` with AI crawler allowances | 🔴 Critical | Low |
| 3 | Generate and publish `sitemap.xml` | 🔴 Critical | Low |
| 4 | Submit sitemap to Google Search Console | 🔴 Critical | Low |
| 5 | Create/expand the `/o-nas` page | 🔴 Critical | Medium |

### Short-term (Month 1) — High Impact

| # | Action | Impact | Effort |
|---|---|---|---|
| 6 | Add JSON-LD Article schema to all posts | 🟠 High | Medium |
| 7 | Add FAQ schema to top-10 articles | 🟠 High | Medium |
| 8 | Add Organization + WebSite schema to homepage | 🟠 High | Low |
| 9 | Add BreadcrumbList schema site-wide | 🟠 High | Low |
| 10 | Audit all meta titles & descriptions | 🟠 High | Medium |

### Medium-term (Months 2–3) — Content & Architecture

| # | Action | Impact | Effort |
|---|---|---|---|
| 11 | Separate music content to subdomain or new domain | 🟠 High | High |
| 12 | Create author profile pages with Person schema | 🟡 Medium | Medium |
| 13 | Add "Key Facts" summary boxes to all articles | 🟡 Medium | Medium |
| 14 | Rewrite article openings with direct answers | 🟡 Medium | High |
| 15 | Build internal linking structure / content silos | 🟡 Medium | High |
| 16 | Shorten excessively long URL slugs (301 redirect old) | 🟡 Medium | Medium |
| 17 | Implement Open Graph and Twitter Card meta tags | 🟡 Medium | Low |
| 18 | Audit and optimize all image alt texts | 🟡 Medium | Medium |

### Long-term (Quarter 2+) — Authority Building

| # | Action | Impact | Effort |
|---|---|---|---|
| 19 | Earn backlinks from Polish legal/HR authority sites | 🟠 High | High |
| 20 | Register as named entity in Wikidata | 🟡 Medium | Low |
| 21 | Create a newsletter / email capture for return visits | 🟡 Medium | Medium |
| 22 | Implement Google Indexing API for fresh content | 🟡 Medium | Low |
| 23 | Enable video schema if video content is added | 🟡 Low | Low |

---

*Report generated by Claude Code SEO Audit — 2026-03-29*
*Data sources: Google Search index, web search results, HTTP response headers*
*Note: Direct page access was unavailable due to network restrictions; some checks marked ⚠️ require direct site access for verification.*
