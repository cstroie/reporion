# Privacy notice: a template for the public site

A skeleton of the information GDPR articles 13 and 14 ask for. Copy it into an ordinary page
(for example `site:privacy`, `visibility: public`) and link it from `site:home`. Replace every
`[…]`, delete what does not apply, and have it read by your data protection officer. **This is
not legal advice.** The text is in Romanian, as the site's content is (D26). What Reporion itself
does with the data is described in [compliance-analysis.md](compliance-analysis.md).

There are two audiences, and most deployments need both sections:

- people who read the public site, whose data is little more than the web server's logs;
- patients whose reports are written and stored in the instance. Their notice is usually the
  clinic's or hospital's general one. Make sure that notice names this processing, or publish
  the second section.

---

```markdown
---
title: Informare privind prelucrarea datelor cu caracter personal
visibility: public
---

# Informare privind prelucrarea datelor cu caracter personal

Ultima actualizare: [data]

## Cine prelucrează datele

Operator: [denumirea unității medicale / cabinetului], [adresa], [CUI], [e-mail], [telefon].
Responsabil cu protecția datelor (DPO): [nume sau funcție], [e-mail].

## Vizitatorii acestui site

Paginile publice se citesc fără cont. Serverul web păstrează, pentru securitate și depanare,
adresa IP, data și ora, pagina cerută și tipul de browser, timp de [n] zile. Site-ul nu
folosește cookie-uri de urmărire sau de publicitate. Un cookie strict necesar se setează doar la
autentificarea personalului, iar preferința de temă (luminoasă sau întunecată) rămâne în
browserul dumneavoastră.
Temei: interesul legitim de a asigura funcționarea și securitatea site-ului (art. 6 alin. (1)
lit. f) GDPR).

## Pacienții ale căror rapoarte sunt redactate în această aplicație

**Ce date:** numele, CNP-ul, anul nașterii, sexul, indicația investigației, datele investigației
și raportul medical (date privind sănătatea).

**Scop și temei:** întocmirea, semnarea, păstrarea și transmiterea rapoartelor de imagistică
medicală. Temeiul este art. 9 alin. (2) lit. h) GDPR, cu art. 9 alin. (3): prelucrarea de
către profesioniști supuși secretului profesional, în scopul diagnosticului medical. Se aplică
și art. 6 alin. (1) lit. c) (obligații legale privind documentația medicală) și [Legea 46/2003,
Legea 95/2006, alte norme aplicabile].

**Cine are acces:** medicii și personalul autorizat al [unității], fiecare doar la secțiunile
pentru care are drept de acces. Fiecare acces și fiecare modificare sunt înregistrate.
[Destinatari: medicul trimițător, unitatea care a efectuat examinarea, alții.]

**Asistent AI (dacă este activat):** pentru a propune formulări, aplicația poate trimite textul
raportului unui serviciu de inteligență artificială. Numele, CNP-ul, numărul de examinare și
datele de contact sunt eliminate înainte de trimitere. Serviciul folosit este [denumirea
furnizorului], [în rețeaua proprie / în UE / în afara UE, în baza: decizie de adecvare / clauze
contractuale standard]. Propunerile sunt verificate și asumate de medic, care semnează raportul.
Nu se iau decizii automate cu efect asupra dumneavoastră.

**Cât timp:** rapoartele se păstrează [perioada prevăzută de lege pentru documentația medicală],
apoi [se șterg / se arhivează]. Copiile de siguranță se păstrează [n] zile/luni.

**Unde:** pe serverele [unității], în [localitatea/țara]. [Copii de siguranță criptate la ...]

## Drepturile dumneavoastră

Aveți dreptul de acces, de rectificare, de ștergere (în limitele obligației legale de păstrare
a documentației medicale), de restricționare, de opoziție și dreptul de a depune plângere la
Autoritatea Națională de Supraveghere a Prelucrării Datelor cu Caracter Personal
(www.dataprotection.ro). Cererile se trimit la [e-mail / adresă]; răspundem în cel mult o lună.
```

---

## What to check before publishing

- The retention period for imaging reports and documentation that applies to your unit (see
  `compliance-analysis.md`, patient rights and medical records).
- That every AI server in Admin → AI has a processor agreement. For one outside the EU, record
  the transfer basis, and set its `region` so Admin → AI shows it.
- Whether a DPIA is done. For large-scale health data it almost always is required (GDPR art. 35).
- That the web server's own log retention matches what the notice says.
