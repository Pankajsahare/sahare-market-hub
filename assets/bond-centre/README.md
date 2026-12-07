# Bond Centre assets

- `bond-centre.js` — site हीच file load करते (minified). वाचता येणारा मूळ code private repo `Pankajsahare/advisor4u-site-source` मध्ये आहे.
- `bond-centre.css`, `logo.png` — current styles आणि PDF साठी logo.
- `bond-centre-v7.5.css` — CSS versioned for Bond Centre v7.5 / A4U Bond Centre v6.1 compatibility.

`main` वर `assets/` मध्ये बदल झाला की "Purge jsDelivr cache" workflow (`.github/workflows/purge_jsdelivr.yml`) CDN ताजं करतो, त्यामुळे प्रकाशित URLs cache पुरातन राहणार नाहीत.
