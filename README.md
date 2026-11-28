# Audit PDF Biblioteca — versiunea 2

## Scop
1. `audit.php` citeste pagini de publicatii sau sitemap-uri si scrie `raport_linkuri.csv` cu descarcarile PDF defecte; verifica semnatura `%PDF-`, nu numai codul HTTP.
2. `admin.php` afiseaza intr-un panou protejat raportul, propune `.pd` → `.pdf`, are `VERIFICA PDF` si `REPARA`.
3. `REPARA` actualizeaza valoarea dintr-o **singura** inregistrare a unei baze de date MySQL, doar daca verificarea serverului confirme un PDF real, si scrie jurnalul vechi/nou pentru restaurare manuala.

## Instalare
- Necesita PHP 8.1+, cURL, DOM, SimpleXML, PDO MySQL, drepturi de administrare asupra site-ului si HTTPS.
- Fisierele `config.php`, `raport_linkuri.csv`, `jurnal_reparatii.jsonl` trebuie tinute in afara `public_html` (sau protejate explicit la acces HTTP). `admin.php` poate fi publicat separat, intr-un director administrativ protejat suplimentar.
- Copiati `config.example.php` ca `config.php`. Configurati conexiunea si **numele reale** ale tabelei/coloanei in care se afla linkul ori filename-ul. Schema DB a site-ului nu este cunoscuta.
- Setati variabilele de mediu `AUDIT_ADMIN_PASSWORD` (minimum 12 caractere), `AUDIT_DB_DSN`, `AUDIT_DB_USER`, `AUDIT_DB_PASSWORD`.
- `pdf_root` optional verifica si un PDF stocat local cu numele exact, in folderul indicat; nu face cautare aproximativa si nu modifica fisiere.
- Generati raportul: `php audit.php pages.txt raport_linkuri.csv`. `pages.txt` accepta pagini de publicatii, linkuri directe de descarcare si sitemap-uri. Exemplu inclus.
- Deschideti `admin.php`, autentificati-va, verificati propunerea si apoi apasati `REPARA`. Butonul este activ doar 5 minute dupa verificare; la reparare se verifica PDF-ul din nou.
- Reexecutati auditul si inspectati jurnalul. **Testati mai intai pe o copie de test a bazei de date**, faceti backup DB inainte de productie.

## Limitari importante
- `dl.asp` este un endpoint ASP, nu PHP; codul PHP trebuie instalat pe un server cu PHP disponibil (poate fi separat de site). Nu se poate pune arbitrar PHP intr-un server IIS/ASP fara configurare.
- Un `403`/blocaj anti-bot sau un raspuns fara `%PDF-` nu demonstreaza singur ca utilizatorii nu pot descarca. Verificati manual false positive-urile.
- O modificare `.pd` în `.pdf` este doar o **ipoteza** si nu e executata daca versiunea `.pdf` nu livreaza un PDF valid.
- Actualizarea DB functioneaza numai cand adresa este stocata exact in coloana configurata. Daca URL-urile sunt generate din alte campuri, ASP, fisiere sau alt model de date, este necesar un adaptor la schema reala, altfel afiseaza eroare si nu modifica nimic.
- Scriptul nu poate identifica in siguranta toate documentele de pe server fara lista paginilor/sitemap si acces la fisiere. Pentru milioane de intrari implementati audit in loturi, respectand limitele de trafic si politicile site-ului.
- Jurnalul nu tine loc de backup complet al bazei de date. Nu exista buton de reparare generica pentru 404/403/timeout, tocmai pentru a evita legarea unui document gresit.

## Exemple
- `...filename=principii-tehnici-microbiologie-generala_vol-II_1993.pd` → candidat `.pdf`.
- `...filename=Manolache_HISTOLOGIA-ORGANELOR_vol-I_2002.pd` → candidat `.pdf`.
- Titlurile din catalog si numele PDF-urilor pot fi diferite: validarea `%PDF-` confirma tipul de fisier, **nu identitatea bibliografica a continutului**. Un sistem complet ar compara si metadatele PDF ori inregistrarile din catalog.
