# Certificats des autorités internes

Déposez ici le certificat de l'**autorité racine de l'entreprise** (et des autorités intermédiaires s'il y en a), au format **PEM / Base64** (le fichier commence par `-----BEGIN CERTIFICATE-----`), avec l'extension `.crt`, `.cer` ou `.pem`.

Ils sont ajoutés aux autorités de confiance de l'image Docker. C'est nécessaire quand le proxy de l'entreprise inspecte le HTTPS : sans eux, la construction de l'image échoue (« SSL certificate problem: unable to get local issuer certificate ») lors du téléchargement du pilote SQL Server (`curl`, `pecl`) ou des dépendances (`composer`), et les appels HTTPS de Calipso vers EasyVista peuvent être refusés.

Exporter le certificat depuis Windows : ouvrir un site HTTPS dans Edge ou Chrome → cadenas → « Le certificat est valide » → onglet **Détails** → sélectionner la ligne **la plus haute** de la hiérarchie → **Exporter…** → format **« X.509 encodé en base 64 (.CER) »**.

Puis reconstruire l'image :

```powershell
docker compose up -d --build
```

Ce sont des certificats publics (aucune clé privée) : ils peuvent être versionnés.
