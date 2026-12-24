"""Import d'un planning trimestriel au format XLSX.

Lit le tableau tenu à la main (un samedi par colonne, un rôle par ligne)
et en tire des données propres : rôles, personnes, affectations et
historique de service. N'utilise que la bibliothèque standard de Python.

Usage :
    python3 -m germ.import_planning PLANNING.xlsx [--alias alias.json]
        [--sortie planning.json] [--resume] [--tous-les-roles]
"""

from __future__ import annotations

import argparse
import datetime as dt
import json
import re
import sys
import unicodedata
import zipfile
import xml.etree.ElementTree as ET
from collections import Counter, defaultdict
from dataclasses import dataclass, field

NS = {
    "m": "http://schemas.openxmlformats.org/spreadsheetml/2006/main",
    "r": "http://schemas.openxmlformats.org/officeDocument/2006/relationships",
    "rel": "http://schemas.openxmlformats.org/package/2006/relationships",
}


@dataclass(frozen=True)
class Role:
    cle: str
    libelle: str
    equipe: str
    places: int
    motif: str  # expression régulière sur le libellé normalisé de la colonne B
    v1: bool = False  # rôle couvert par la première version


ROLES = [
    Role("entretien", "Entretien", "diaconat", 3, r"^ENTRETIEN$"),
    Role("service", "Service", "diaconat", 4, r"^SERVICE$"),
    Role("tresorerie", "Trésorerie", "tresorerie", 1, r"^TRESORERIE$"),
    Role("projection_video", "Diaporama et vidéo", "technique", 2, r"^DIAPORAMA", v1=True),
    Role("sonorisation", "Sonorisation", "technique", 2, r"^SONORISATION$", v1=True),
    Role("presidence_catechese", "Présidence catéchèse", "catechese", 1, r"^PRESIDENCE CATECHESE$"),
    Role("exhortation", "Exhortation", "liturgie", 1, r"^EXHORTATION$"),
    Role("musique", "Musique", "musique", 1, r"^MUSIQUE$"),
    Role("chantres", "Chantres", "musique", 3, r"^CHANTRES$"),
    Role("message_enfants", "Message aux enfants", "enfants", 1, r"^MESSAGE AUX ENFANTS$"),
    Role("presidence_culte", "Présidence du culte", "corps_pastoral", 1, r"^PRESIDENCE CULTE$"),
    Role("lecture_biblique", "Lecture biblique", "liturgie", 1, r"^LECTURE BIBLIQUE$"),
    Role("predication", "Prédication", "corps_pastoral", 1, r"^PREDICATION NANTES$"),
]

# Valeurs qui ne désignent pas une personne : thème, rôle générique ou programme.
NON_PERSONNES = {"PASTEUR", "SANTE", "COMMUNION"}

# Mots qui signalent un programme particulier pour le samedi de la colonne.
PROGRAMMES = {
    "sainte_cene": re.compile(r"COMMUNION|SAINTE CENE"),
    "retraite": re.compile(r"RETRAITE"),
}

# Lignes des autres lieux de culte, hors du périmètre de Nantes.
AUTRES_LIEUX = re.compile(r"NORD LOIRE|BROUZILS")

# Ligne qui ferme la partie « culte du samedi matin ».
FIN_CULTE = re.compile(r"^(SABBAT APRES-MIDI|EN SEMAINE)")


def sans_accents(texte: str) -> str:
    decompose = unicodedata.normalize("NFD", texte)
    return "".join(c for c in decompose if unicodedata.category(c) != "Mn")


def normaliser_libelle(texte: str) -> str:
    texte = sans_accents(texte).upper().replace(".", " ")
    return re.sub(r"\s+", " ", texte).strip()


def normaliser_nom(texte: str) -> str:
    """Majuscules, espaces réduits ; les accents sont gardés."""
    return re.sub(r"\s+", " ", texte).strip().upper()


# --- Lecture du fichier XLSX -------------------------------------------------


def _colonne(ref: str) -> int:
    lettres = re.match(r"[A-Z]+", ref).group(0)
    n = 0
    for c in lettres:
        n = n * 26 + ord(c) - 64
    return n


def _ligne(ref: str) -> int:
    return int(re.search(r"\d+", ref).group(0))


def _texte(element) -> str:
    return "".join(t.text or "" for t in element.iter(f"{{{NS['m']}}}t"))


def lire_feuille(chemin: str) -> tuple[dict[tuple[int, int], object], bool]:
    """Renvoie les cellules de la première feuille, indexées par (ligne, colonne).

    Les textes restent des str, les nombres deviennent des float.
    Le booléen indique si le classeur compte les dates depuis 1904.
    """
    with zipfile.ZipFile(chemin) as z:
        classeur = ET.fromstring(z.read("xl/workbook.xml"))
        pr = classeur.find("m:workbookPr", NS)
        date1904 = pr is not None and pr.get("date1904") in ("1", "true")

        premiere = classeur.find("m:sheets/m:sheet", NS)
        rid = premiere.get(f"{{{NS['r']}}}id")
        liens = ET.fromstring(z.read("xl/_rels/workbook.xml.rels"))
        cible = next(l.get("Target") for l in liens if l.get("Id") == rid)
        cible = cible.lstrip("/")
        if not cible.startswith("xl/"):
            cible = "xl/" + cible

        partages: list[str] = []
        if "xl/sharedStrings.xml" in z.namelist():
            racine = ET.fromstring(z.read("xl/sharedStrings.xml"))
            partages = [_texte(si) for si in racine.findall("m:si", NS)]

        feuille = ET.fromstring(z.read(cible))

    cellules: dict[tuple[int, int], object] = {}
    for c in feuille.iter(f"{{{NS['m']}}}c"):
        ref, type_ = c.get("r"), c.get("t")
        v = c.find("m:v", NS)
        if type_ == "s" and v is not None:
            valeur: object = partages[int(v.text)]
        elif type_ == "inlineStr":
            valeur = _texte(c)
        elif type_ in ("str", "e") and v is not None:
            valeur = v.text or ""
        elif v is not None and v.text is not None:
            try:
                valeur = float(v.text)
            except ValueError:
                valeur = v.text
        else:
            continue
        if isinstance(valeur, str) and not valeur.strip():
            continue
        cellules[(_ligne(ref), _colonne(ref))] = valeur
    return cellules, date1904


def date_excel(nombre: float, date1904: bool = False) -> dt.date:
    origine = dt.date(1904, 1, 1) if date1904 else dt.date(1899, 12, 30)
    return origine + dt.timedelta(days=int(nombre))


# --- Découpage des cellules ---------------------------------------------------

_INITIALE = re.compile(r"^[A-ZÀ-Ý]\.?$")


def decouper(cellule: str, places: int) -> list[str]:
    """Sépare les noms d'une cellule.

    Les retours à la ligne et « / » séparent toujours. Un espace ne sépare que
    si la cellule contient moins de noms que de places à remplir : on évite
    ainsi de couper un nom composé tenu seul. Une initiale (« P. ») reste
    attachée au prénom qui la précède.
    """
    morceaux = [m.strip() for m in re.split(r"[\n/]", cellule) if m.strip()]
    if len(morceaux) >= places:
        return morceaux
    resultat: list[str] = []
    for morceau in morceaux:
        mots = morceau.split()
        if len(mots) == 1 or len(morceaux) >= places:
            resultat.append(morceau)
            continue
        noms: list[str] = []
        for mot in mots:
            if noms and _INITIALE.match(mot):
                noms[-1] += " " + mot
            else:
                noms.append(mot)
        resultat.extend(noms)
    return resultat


# --- Analyse du planning ------------------------------------------------------


@dataclass
class Planning:
    samedis: list[dt.date]
    roles: list[Role]
    affectations: list[dict] = field(default_factory=list)
    programmes: dict[str, list[str]] = field(default_factory=dict)
    non_personnes: list[dict] = field(default_factory=list)
    alertes: list[str] = field(default_factory=list)


def _trouver_ligne_des_dates(cellules, date1904) -> tuple[int, dict[int, dt.date]]:
    par_ligne: dict[int, dict[int, dt.date]] = defaultdict(dict)
    for (l, c), v in cellules.items():
        # Entre 2000 et 2100 : une date sous forme de numéro de série.
        if isinstance(v, float) and 36526 <= v <= 73051:
            par_ligne[l][c] = date_excel(v, date1904)
    for l in sorted(par_ligne):
        if len(par_ligne[l]) >= 2:
            return l, par_ligne[l]
    raise ValueError("Aucune ligne de dates trouvée dans la feuille.")


def analyser(cellules, date1904=False, alias=None, roles=ROLES) -> Planning:
    """Analyse la partie « culte du samedi matin » pour les rôles demandés.

    Les lignes de rôles connus mais non demandés sont lues pour détecter les
    programmes particuliers, sans produire d'affectation.
    """
    alias = {normaliser_nom(k): normaliser_nom(v) for k, v in (alias or {}).items()}
    ligne_dates, colonnes = _trouver_ligne_des_dates(cellules, date1904)
    planning = Planning(samedis=[colonnes[c] for c in sorted(colonnes)], roles=list(roles))
    derniere = max(l for l, _ in cellules)

    lignes_culte: list[int] = []
    lignes_roles: list[tuple[int, Role]] = []
    for l in range(ligne_dates + 1, derniere + 1):
        libelle = cellules.get((l, 2))
        if not isinstance(libelle, str):
            continue
        norme = normaliser_libelle(libelle)
        if FIN_CULTE.match(norme):
            break
        lignes_culte.append(l)
        role = next((r for r in roles if re.search(r.motif, norme)), None)
        if role is not None:
            lignes_roles.append((l, role))
        elif not (AUTRES_LIEUX.search(norme)
                  or any(re.search(r.motif, norme) for r in ROLES)):
            planning.alertes.append(f"Ligne {l} non reconnue : « {norme} »")

    programmes: dict[str, set[str]] = defaultdict(set)
    for l in lignes_culte:
        for c, date in colonnes.items():
            valeur = cellules.get((l, c))
            if isinstance(valeur, str):
                for p, motif in PROGRAMMES.items():
                    if motif.search(normaliser_libelle(valeur)):
                        programmes[p].add(date.isoformat())

    for l, role in lignes_roles:
        for c, date in colonnes.items():
            valeur = cellules.get((l, c))
            if not isinstance(valeur, str):
                continue
            norme_cellule = normaliser_libelle(valeur)
            trouves = [p for p, motif in PROGRAMMES.items() if motif.search(norme_cellule)]
            if trouves and role.places == 1:
                # Une cellule qui annonce un programme ne contient pas de nom.
                continue
            for nom in decouper(valeur, role.places):
                nom = normaliser_nom(nom)
                nom = alias.get(nom, nom)
                if normaliser_libelle(nom) in NON_PERSONNES:
                    planning.non_personnes.append(
                        {"date": date.isoformat(), "role": role.cle, "valeur": nom}
                    )
                    continue
                planning.affectations.append(
                    {"date": date.isoformat(), "role": role.cle, "personne": nom}
                )

    planning.programmes = {p: sorted(d) for p, d in sorted(programmes.items())}
    planning.alertes.extend(_alertes_noms(planning.affectations))
    return planning


def _distance(a: str, b: str) -> int:
    precedente = list(range(len(b) + 1))
    for i, ca in enumerate(a, 1):
        courante = [i]
        for j, cb in enumerate(b, 1):
            courante.append(min(precedente[j] + 1, courante[j - 1] + 1,
                                precedente[j - 1] + (ca != cb)))
        precedente = courante
    return precedente[-1]


def _alertes_noms(affectations: list[dict]) -> list[str]:
    noms = sorted({a["personne"] for a in affectations})
    alertes = []
    for i, a in enumerate(noms):
        for b in noms[i + 1:]:
            meme_prenom = a.split()[0] == b.split()[0]
            if meme_prenom and (len(a.split()) > 1 or len(b.split()) > 1):
                alertes.append(f"Même prénom, à distinguer : {a} / {b}")
            elif _distance(sans_accents(a), sans_accents(b)) <= 1:
                alertes.append(f"Noms très proches, peut-être la même personne : {a} / {b}")
    return alertes


# --- Résultats ----------------------------------------------------------------


def historique(planning: Planning) -> list[dict]:
    """Pour chaque personne : rôles tenus, nombre de samedis, dernier samedi."""
    par_personne: dict[str, list[dict]] = defaultdict(list)
    for a in planning.affectations:
        par_personne[a["personne"]].append(a)
    lignes = []
    for nom, liste in par_personne.items():
        lignes.append({
            "personne": nom,
            "samedis": len({a["date"] for a in liste}),
            "dernier_samedi": max(a["date"] for a in liste),
            "roles": dict(sorted(Counter(a["role"] for a in liste).items())),
        })
    return sorted(lignes, key=lambda x: (-x["samedis"], x["personne"]))


def doubles_roles(planning: Planning) -> list[dict]:
    par_jour: dict[tuple[str, str], list[str]] = defaultdict(list)
    for a in planning.affectations:
        par_jour[(a["date"], a["personne"])].append(a["role"])
    return [
        {"date": d, "personne": p, "roles": r}
        for (d, p), r in sorted(par_jour.items()) if len(r) > 1
    ]


def postes_vides(planning: Planning) -> list[dict]:
    remplis = Counter((a["date"], a["role"]) for a in planning.affectations)
    vides = []
    for date in planning.samedis:
        for role in planning.roles:
            n = remplis[(date.isoformat(), role.cle)]
            if n < role.places:
                vides.append({"date": date.isoformat(), "role": role.cle,
                              "manquants": role.places - n})
    return vides


def vers_dict(planning: Planning) -> dict:
    return {
        "samedis": [d.isoformat() for d in planning.samedis],
        "roles": [{"cle": r.cle, "libelle": r.libelle, "equipe": r.equipe,
                   "places": r.places} for r in planning.roles],
        "programmes": planning.programmes,
        "affectations": planning.affectations,
        "historique": historique(planning),
        "doubles_roles": doubles_roles(planning),
        "postes_vides": postes_vides(planning),
        "non_personnes": planning.non_personnes,
        "alertes": planning.alertes,
    }


def resume_texte(donnees: dict) -> str:
    l = [f"{len(donnees['samedis'])} samedis, du {donnees['samedis'][0]} "
         f"au {donnees['samedis'][-1]}"]
    l.append("Rôles : " + ", ".join(r["libelle"] for r in donnees["roles"]))
    for p, dates in donnees["programmes"].items():
        l.append(f"Programme {p} : {', '.join(dates)}")
    l.append("")
    l.append(f"{len(donnees['historique'])} personnes")
    for h in donnees["historique"]:
        roles = ", ".join(f"{k} {v}" for k, v in h["roles"].items())
        l.append(f"  {h['personne']:<20} {h['samedis']:>2} samedis, "
                 f"dernier le {h['dernier_samedi']} ({roles})")
    l.append("")
    l.append(f"Doubles rôles le même samedi : {len(donnees['doubles_roles'])}")
    for d in donnees["doubles_roles"]:
        l.append(f"  {d['date']} {d['personne']} : {', '.join(d['roles'])}")
    l.append(f"Postes non pourvus : {len(donnees['postes_vides'])}")
    for v in donnees["postes_vides"]:
        l.append(f"  {v['date']} {v['role']} : {v['manquants']} manquant(s)")
    if donnees["alertes"]:
        l.append("")
        l.append("À vérifier :")
        l.extend(f"  {a}" for a in donnees["alertes"])
    return "\n".join(l)


def main(argv: list[str] | None = None) -> int:
    p = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    p.add_argument("fichier", help="planning au format .xlsx")
    p.add_argument("--alias", help="JSON {\"variante\": \"nom retenu\"} pour fusionner des orthographes")
    p.add_argument("--sortie", help="fichier JSON à écrire (sinon : sortie standard)")
    p.add_argument("--resume", action="store_true", help="affiche un résumé lisible")
    p.add_argument("--tous-les-roles", action="store_true",
                   help="garde tous les rôles du culte, pas seulement ceux de la V1")
    args = p.parse_args(argv)

    alias = {}
    if args.alias:
        with open(args.alias, encoding="utf-8") as f:
            alias = json.load(f)
    roles = ROLES if args.tous_les_roles else [r for r in ROLES if r.v1]

    cellules, date1904 = lire_feuille(args.fichier)
    donnees = vers_dict(analyser(cellules, date1904, alias, roles))

    if args.resume:
        print(resume_texte(donnees))
    if args.sortie:
        with open(args.sortie, "w", encoding="utf-8") as f:
            json.dump(donnees, f, ensure_ascii=False, indent=2)
    elif not args.resume:
        json.dump(donnees, sys.stdout, ensure_ascii=False, indent=2)
        print()
    return 0


if __name__ == "__main__":
    sys.exit(main())
