"""Tests de l'import, sur un classeur fabriqué avec des noms inventés."""

import datetime as dt
import json
import os
import tempfile
import unittest
import zipfile
from xml.sax.saxutils import escape

from germ import import_planning as ip


def _ref(ligne, colonne):
    lettres = ""
    while colonne:
        colonne, reste = divmod(colonne - 1, 26)
        lettres = chr(65 + reste) + lettres
    return f"{lettres}{ligne}"


def fabriquer_xlsx(chemin, lignes):
    """Écrit un .xlsx minimal. `lignes` : {numéro: [valeur colonne A, B, ...]}.

    Les dates deviennent des numéros de série, les textes des chaînes partagées.
    """
    partages, cellules = [], []
    for num, valeurs in sorted(lignes.items()):
        xml = []
        for col, v in enumerate(valeurs, 1):
            if v is None:
                continue
            ref = _ref(num, col)
            if isinstance(v, dt.date):
                serie = (v - dt.date(1899, 12, 30)).days
                xml.append(f'<c r="{ref}"><v>{serie}.0</v></c>')
            else:
                partages.append(v)
                xml.append(f'<c r="{ref}" t="s"><v>{len(partages) - 1}</v></c>')
        cellules.append(f'<row r="{num}">{"".join(xml)}</row>')
    m = "http://schemas.openxmlformats.org/spreadsheetml/2006/main"
    r = "http://schemas.openxmlformats.org/officeDocument/2006/relationships"
    with zipfile.ZipFile(chemin, "w") as z:
        z.writestr("xl/workbook.xml",
                   f'<workbook xmlns="{m}" xmlns:r="{r}"><workbookPr/><sheets>'
                   f'<sheet name="P" sheetId="1" r:id="rId1"/></sheets></workbook>')
        z.writestr("xl/_rels/workbook.xml.rels",
                   '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                   '<Relationship Id="rId1" Target="worksheets/sheet1.xml"/></Relationships>')
        z.writestr("xl/sharedStrings.xml",
                   f'<sst xmlns="{m}">' + "".join(
                       f'<si><t xml:space="preserve">{escape(t)}</t></si>' for t in partages)
                   + "</sst>")
        z.writestr("xl/worksheets/sheet1.xml",
                   f'<worksheet xmlns="{m}"><sheetData>{"".join(cellules)}</sheetData></worksheet>')


S1, S2, S3 = dt.date(2027, 1, 2), dt.date(2027, 1, 9), dt.date(2027, 1, 16)

PLANNING = {
    1: [None, "ÉGLISE DE TEST"],
    4: [None, None, S1, S2, S3],
    5: ["RESP", "ENTRETIEN", "ALINE\nBRUNO\nCÉCILE", "DORIAN\nALINE\nEMMA", None],
    8: ["RESP", "DIAPORAMAS\nPROD. VIDÉO", "FÉLIX\nGASPARD", "HUGO", "GASPARD \nFELIX"],
    9: ["RESP", "SONORISATION", "IRIS\nJULES", "JULES / KARL", "IRIS\nHUGO"],
    10: ["RESP", "PRÉSIDENCE\nCATÉCHÈSE", "LÉA", "RETRAITE\nSPIRITUELLE", "LÉA"],
    13: ["RESP", "CHANTRES", "BASILE P. NINA OSCAR", None, "NINA\nHUGO\nBASILE R."],
    17: ["CP", "PRÉDICATION\nNANTES", "PASTEUR", "LOUIS ARTHUR", "COMMUNION"],
    18: ["X", "PRÉDICATION\nNORD LOIRE", "PASTEUR", None, None],
    19: [None, "LIGNE INCONNUE", "X", None, None],
    21: [None, "SABBAT\nAPRÈS-MIDI", "REPAS", None, None],
    23: [None, "EN SEMAINE", dt.date(2027, 1, 3)],
    24: [None, "SONORISATION", "NE PAS LIRE"],
}


class TestDecoupage(unittest.TestCase):
    def test_retour_a_la_ligne_et_barre(self):
        self.assertEqual(ip.decouper("A\nB / C", 3), ["A", "B", "C"])

    def test_espace_quand_il_manque_des_noms(self):
        self.assertEqual(ip.decouper("BASILE P. NINA OSCAR", 3), ["BASILE P.", "NINA", "OSCAR"])

    def test_nom_compose_seul_sur_une_place(self):
        self.assertEqual(ip.decouper("LOUIS ARTHUR", 1), ["LOUIS ARTHUR"])

    def test_assez_de_noms_on_ne_coupe_pas_les_espaces(self):
        self.assertEqual(ip.decouper("NINA\nHUGO\nBASILE R.", 3), ["NINA", "HUGO", "BASILE R."])


class TestAnalyse(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.dossier = tempfile.mkdtemp()
        cls.fichier = os.path.join(cls.dossier, "test.xlsx")
        fabriquer_xlsx(cls.fichier, PLANNING)
        cls.cellules, cls.d1904 = ip.lire_feuille(cls.fichier)

    def analyser(self, v1=True, alias=None):
        roles = [r for r in ip.ROLES if r.v1] if v1 else ip.ROLES
        return ip.vers_dict(ip.analyser(self.cellules, self.d1904, alias, roles))

    def test_samedis(self):
        self.assertEqual(self.analyser()["samedis"], ["2027-01-02", "2027-01-09", "2027-01-16"])

    def test_v1_ne_garde_que_la_technique(self):
        roles = {a["role"] for a in self.analyser()["affectations"]}
        self.assertEqual(roles, {"projection_video", "sonorisation"})

    def test_lecture_s_arrete_au_samedi_apres_midi(self):
        noms = {a["personne"] for a in self.analyser()["affectations"]}
        self.assertNotIn("NE PAS LIRE", noms)

    def test_programmes_detectes_hors_des_roles_v1(self):
        self.assertEqual(self.analyser()["programmes"],
                         {"retraite": ["2027-01-09"], "sainte_cene": ["2027-01-16"]})

    def test_historique(self):
        h = {x["personne"]: x for x in self.analyser()["historique"]}
        self.assertEqual(h["HUGO"]["samedis"], 2)
        self.assertEqual(h["HUGO"]["roles"], {"projection_video": 1, "sonorisation": 1})
        self.assertEqual(h["JULES"]["dernier_samedi"], "2027-01-09")

    def test_postes_vides(self):
        self.assertEqual(self.analyser()["postes_vides"],
                         [{"date": "2027-01-09", "role": "projection_video", "manquants": 1}])

    def test_variantes_signalees_puis_fusionnees(self):
        donnees = self.analyser()
        self.assertTrue(any("FELIX / FÉLIX" in a for a in donnees["alertes"]))
        fusion = self.analyser(alias={"Felix": "FÉLIX"})
        h = {x["personne"]: x for x in fusion["historique"]}
        self.assertEqual(h["FÉLIX"]["samedis"], 2)
        self.assertNotIn("FELIX", h)

    def test_tous_les_roles(self):
        d = self.analyser(v1=False)
        noms = {a["personne"] for a in d["affectations"]}
        self.assertTrue({"BASILE P.", "NINA", "OSCAR", "LOUIS ARTHUR", "BASILE R."} <= noms)
        self.assertNotIn("PASTEUR", noms)
        self.assertNotIn("RETRAITE", " ".join(noms))
        self.assertIn({"date": "2027-01-02", "role": "predication", "valeur": "PASTEUR"},
                      d["non_personnes"])
        doubles = {(x["date"], x["personne"]) for x in d["doubles_roles"]}
        self.assertIn(("2027-01-16", "HUGO"), doubles)
        self.assertTrue(any("LIGNE INCONNUE" in a for a in d["alertes"]))
        self.assertFalse(any("NORD LOIRE" in a for a in d["alertes"]))
        self.assertTrue(any("BASILE P. / BASILE R." in a for a in d["alertes"]))

    def test_ligne_de_commande(self):
        sortie = os.path.join(self.dossier, "out.json")
        self.assertEqual(ip.main([self.fichier, "--sortie", sortie]), 0)
        with open(sortie, encoding="utf-8") as f:
            self.assertEqual(len(json.load(f)["samedis"]), 3)


if __name__ == "__main__":
    unittest.main()
