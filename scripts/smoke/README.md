# Kontrola živého webu po nasazení

Po každém nahrání nové verze AoZ na web (a promazání Cloudflare):

```
node scripts/smoke/live-smoke.js https://artofzivot.cz --expect-version 1.10.13
```

Test v prohlížeči projde místa, kde se v minulosti opakovaně objevovaly
chyby: stránkování (obchod, kategorie, hledání, profil značky, seznam
značek), řazení, přepínač Kč / €, košík, pokladnu se SK adresou, blog,
registraci a mobilní zobrazení. Nic neobjednává – produkty dá do košíku
a na konci je odebere. Při chybě skončí kódem 1 a vypíše, co selhalo.

Nové opravené chyby sem přidávej jako další kontrolu, ať se nevracejí.
