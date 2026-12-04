<script setup>
import { reactive, computed, nextTick, ref, watch, onMounted, onBeforeUnmount } from 'vue'
import axios from 'axios'
import { state, fcfa, toast, go } from '../store.js'
import { FAMILLES, FAMILLE_PAR_DEFAUT } from '@/constants/familles.js'

// Initialisation des sélections des lignes acceptées pour chaque devis
const selections = reactive(Object.fromEntries((state.user.devis || []).map(devis => [
  devis.id,
  (devis.lignes || []).filter(ligne => ligne.is_accepted).map(ligne => ligne.id),
])))

const submitting = reactive({})
const errors = reactive({})

// ---------- Modal ----------
const devisOuvertId = ref(null)
const devisOuvert = computed(() => (state.user.devis || []).find(d => d.id === devisOuvertId.value) || null)
const bodyOverflowAvantModal = ref('')
const previewStage = ref(null)
const feuilleDevis = ref(null)
const pdfEnCours = ref(false)

function ajusterFeuille() {
  const sheet = feuilleDevis.value
  const stage = previewStage.value
  if (!sheet || !stage) return

  const zoomActuel = Number.parseFloat(sheet.style.zoom) || 1
  const dimensions = sheet.getBoundingClientRect()
  const largeur = dimensions.width / zoomActuel
  const hauteur = dimensions.height / zoomActuel
  const zoom = Math.min(1, (stage.clientWidth - 16) / largeur, (stage.clientHeight - 16) / hauteur)

  sheet.style.zoom = String(Math.max(0.1, zoom))
}

function imprimerDevis() {
  window.print()
}

async function telechargerPdf() {
  const devis = devisOuvert.value
  const sheet = feuilleDevis.value

  if (!devis || !sheet) {
    errors[devisOuvertId.value] = 'Le devis ne peut pas être préparé pour l’export.'
    return
  }

  const zoomAvantExport = sheet.style.zoom
  const largeurAvantExport = sheet.style.width
  pdfEnCours.value = true
  errors[devis.id] = ''
  sheet.style.zoom = '1'
  sheet.style.width = '194mm'

  try {
    await nextTick()
    const { default: html2pdf } = await import('html2pdf.js')
    await html2pdf()
      .set({
        margin: 8,
        filename: `${devis.ref || `Devis-${devis.id}`}.pdf`,
        image: { type: 'jpeg', quality: 0.98 },
        html2canvas: { scale: 2, useCORS: true, backgroundColor: '#ffffff' },
        jsPDF: { unit: 'mm', format: 'a4', orientation: 'portrait' },
        pagebreak: { mode: ['css', 'legacy'], avoid: ['.dv-infos', '.qwrap', '.quote-totals', '.dv-condition', '.dv-legal'] },
      })
      .from(sheet)
      .save()
  } catch (error) {
    console.error('Erreur lors de l’export du devis en PDF :', error)
    errors[devis.id] = 'Impossible de générer le PDF. Réessayez.'
  } finally {
    sheet.style.zoom = zoomAvantExport
    sheet.style.width = largeurAvantExport
    pdfEnCours.value = false
    await nextTick()
    ajusterFeuille()
  }
}

function ouvrirDevis(devis) {
  errors[devis.id] = ''
  devisOuvertId.value = devis.id
}
function fermerDevis() {
  devisOuvertId.value = null
}
function gererEchap(event) {
  if (event.key === 'Escape') fermerDevis()
}

watch(devisOuvertId, async (id) => {
  if (id !== null) {
    bodyOverflowAvantModal.value = document.body.style.overflow
    document.body.style.overflow = 'hidden'
    await nextTick()
    ajusterFeuille()
  } else {
    document.body.style.overflow = bodyOverflowAvantModal.value
  }
})

onMounted(() => {
  window.addEventListener('keydown', gererEchap)
  window.addEventListener('resize', ajusterFeuille)
})
onBeforeUnmount(() => {
  window.removeEventListener('keydown', gererEchap)
  window.removeEventListener('resize', ajusterFeuille)
  document.body.style.overflow = bodyOverflowAvantModal.value
})

// ---------- Logique devis ----------
const isSelected = (devis, ligne) => (selections[devis.id] || []).includes(ligne.id)

const statutAffiche = devis => {
  if (devis?.facture) {
    const total = Number(devis.facture.montant_total || 0)
    const paye = Number(devis.facture.montant_paye || 0)
    return total > 0 && paye >= total ? 'Soldé' : 'Facturé'
  }

  return devis?.statut || 'En attente'
}

const estSolde = devis => Boolean(devis?.facture) && Number(devis.facture.montant_total || 0) > 0 && Number(devis.facture.montant_paye || 0) >= Number(devis.facture.montant_total || 0)

// Montant de la remise par ligne (pour le calcul précis)
const montantRemise = l => Number(l.quantite || 0) * Number(l.pu_net || 0) * Number(l.remise || 0) / 100

// Calcul des totaux identiques à FacturationShow.vue (HT, Remises, TVA, Petite Fourniture, TTC)
const calculerTotaux = (devis, lignesSelectionnees) => {
  const ht = lignesSelectionnees.reduce((a, l) => a + Number(l.montant_ht || 0), 0)
  const ttcBrut = lignesSelectionnees.reduce((a, l) => a + Number(l.montant_ttc || 0), 0)
  const remises = Math.round(lignesSelectionnees.reduce((a, l) => a + montantRemise(l), 0))

  const actif = devis.petite_fourniture_active === null || devis.petite_fourniture_active === undefined
    ? true : !!devis.petite_fourniture_active
  const manuel = devis.petite_fourniture_montant !== null && devis.petite_fourniture_montant !== undefined

  let pf = 0
  if (ttcBrut > 0 && actif) {
    pf = manuel
      ? Math.round(ttcBrut + Number(devis.petite_fourniture_montant)) - Math.round(ttcBrut)
      : Math.round(ttcBrut * 1.03) - Math.round(ttcBrut)
  }

  const tva = ttcBrut - ht
  const ttc = Math.round(ttcBrut) + pf

  return { ht, remises, tva, pf, manuel, ttc }
}

// Totaux recalculés en direct à chaque case cochée ou décochée
const totaux = computed(() => Object.fromEntries((state.user.devis || []).map(devis => [
  devis.id,
  calculerTotaux(devis, (devis.lignes || []).filter(l => isSelected(devis, l))),
])))
const nbRetenues = devis => (devis.lignes || []).filter(l => isSelected(devis, l)).length
const nbAValider = computed(() => (state.user.devis || []).filter(d => d.selectionPossible).length)

// Organiser et grouper les lignes par famille selon l'ordre prédéfini dans familles.js
function groupesParFamille(devis) {
  const lignes = devis.lignes || []
  if (!lignes.length) return []

  const groupes = {}

  lignes.forEach(ligne => {
    const familleNom = ligne.famille || FAMILLE_PAR_DEFAUT
    if (!groupes[familleNom]) {
      groupes[familleNom] = []
    }
    groupes[familleNom].push(ligne)
  })

  // Ordre d'affichage basé sur les clés de FAMILLES, puis FAMILLE_PAR_DEFAUT à la fin
  const ordreFamilles = [...Object.keys(FAMILLES), FAMILLE_PAR_DEFAUT]

  const resultat = []
  ordreFamilles.forEach(familleNom => {
    if (groupes[familleNom] && groupes[familleNom].length > 0) {
      resultat.push({
        famille: familleNom,
        lignes: groupes[familleNom],
      })
    }
  })

  // Récupérer les familles non listées s'il y en a
  Object.keys(groupes).forEach(familleNom => {
    if (!ordreFamilles.includes(familleNom) && groupes[familleNom].length > 0) {
      resultat.push({
        famille: familleNom,
        lignes: groupes[familleNom],
      })
    }
  })

  return resultat
}

async function enregistrerChoix(devis) {
  submitting[devis.id] = true
  errors[devis.id] = ''

  try {
    await axios.patch(`/espace-client/api/devis/${devis.id}/choix`, {
      lignes_acceptees: selections[devis.id],
    })

    for (const ligne of devis.lignes) {
      ligne.is_accepted = isSelected(devis, ligne)
    }
    devis.selectionPossible = false
    devis.statut = 'Accepté'
    toast('Votre choix de devis a été transmis au Garage Kagnan.')
  } catch (error) {
    errors[devis.id] = error.response?.data?.message
      || Object.values(error.response?.data?.errors || {}).flat()[0]
      || 'Impossible d’enregistrer votre choix. Réessayez.'
  } finally {
    submitting[devis.id] = false
  }
}

const classeStatut = statut => {
  if (statut === 'Accepté' || statut === 'Soldé') return 'st-ok'
  if (statut === 'Refusé') return 'st-no'
  if (statut === 'Facturé') return 'st-wait'
  return 'st-wait'
}
const iconeStatut = statut => {
  if (statut === 'Accepté' || statut === 'Soldé') return 'fa-circle-check'
  if (statut === 'Refusé') return 'fa-circle-xmark'
  if (statut === 'Facturé') return 'fa-file-invoice-dollar'
  return 'fa-hourglass-half'
}
const teinteStatut = statut => {
  if (statut === 'Accepté' || statut === 'Soldé') return 'tone-ok'
  if (statut === 'Refusé') return 'tone-no'
  return 'tone-wait'
}
const formatDate = date => (date ? new Date(date).toLocaleDateString('fr-FR') : '—')
const f = n => `${Number(n || 0).toLocaleString('fr-FR')} F`
</script>

<template>
  <div>
    <section v-if="state.user.devis && state.user.devis.length" class="card">
      <div class="card-head">
        <div>
          <h3><i class="fa-solid fa-file-invoice"></i> Mes devis</h3>
          <p class="hint">Cliquez sur un devis pour l’ouvrir en entier.</p>
        </div>
        <div class="dv-summary">
          <span class="st st-info">{{ state.user.devis.length }} devis</span>
          <span v-if="nbAValider" class="st st-wait"><i class="fa-solid fa-bell"></i> {{ nbAValider }} à valider</span>
        </div>
      </div>

      <div class="dv-list">
        <button
          v-for="devis in state.user.devis"
          :key="devis.id"
          type="button"
          class="dv-item"
          :class="{ pending: devis.selectionPossible }"
          @click="ouvrirDevis(devis)"
        >
          <span class="dv-icon" :class="teinteStatut(statutAffiche(devis))">
            <i class="fa-solid" :class="iconeStatut(statutAffiche(devis))"></i>
          </span>

          <span class="dv-main">
            <span class="dv-title">
              <strong>{{ devis.ref || `Devis #${devis.id}` }}</strong>
              <span v-if="devis.isComplementaire" class="dv-flag">Complémentaire</span>
              <span v-if="devis.selectionPossible" class="dv-flag">À valider</span>
            </span>
            <span class="dv-obj">{{ devis.objet || 'Prestations et réparations' }}</span>
            <span class="dv-meta">
              <span><i class="fa-solid fa-hashtag"></i>{{ devis.numero_ot || '—' }}</span>
              <span><i class="fa-regular fa-calendar"></i>{{ formatDate(devis.date || devis.created_at) }}</span>
              <span><i class="fa-solid fa-list-ul"></i>{{ (devis.lignes || []).length }} ligne{{ (devis.lignes || []).length > 1 ? 's' : '' }}</span>
            </span>
          </span>

          <span class="dv-side">
            <span class="dv-amount">{{ f(totaux[devis.id].ttc) }}</span>
            <span class="st" :class="classeStatut(statutAffiche(devis))"><i class="fa-solid" :class="iconeStatut(statutAffiche(devis))"></i>{{ statutAffiche(devis) }}</span>
          </span>

          <i class="fa-solid fa-chevron-right dv-arrow" aria-hidden="true"></i>
        </button>
      </div>
    </section>

    <div v-else class="card">
      <div class="empty">
        <i class="fa-solid fa-file-invoice"></i>
        <strong>Aucun devis disponible</strong>
        <p>Aucun devis n’est actuellement associé à votre dossier.</p>
        <button class="btn btn-light" @click="go('suivi')"><i class="fa-solid fa-screwdriver-wrench"></i> Voir le suivi atelier</button>
      </div>
    </div>

    <!-- Modal : devis complet -->
    <div
      v-if="devisOuvert"
      class="dv-modal"
      :class="{ 'pdf-exporting': pdfEnCours }"
      role="dialog"
      aria-modal="true"
      aria-labelledby="dv-modal-title"
    >
      <div class="dv-toolbar">
        <button type="button" class="dv-tool-btn" @click="fermerDevis">
          <i class="fa-solid fa-arrow-left"></i> Retour
        </button>
        <div class="dv-toolbar-actions">
          <button type="button" class="dv-tool-btn" @click="imprimerDevis">
            <i class="fa-solid fa-print"></i> Imprimer
          </button>
          <button type="button" class="dv-tool-btn primary" :disabled="pdfEnCours" @click="telechargerPdf">
            <i class="fa-solid" :class="pdfEnCours ? 'fa-spinner fa-spin' : 'fa-file-pdf'"></i>
            {{ pdfEnCours ? 'Préparation…' : 'Télécharger PDF' }}
          </button>
        </div>
      </div>

      <div ref="previewStage" class="dv-preview-stage">
        <section ref="feuilleDevis" class="dv-box invoice-sheet">
          <header class="dv-header">
          <div class="dv-header-main">
            <span class="kg-logo-noel"><img src="/images/logo-kagnan.png" alt="Garage Kagnan" class="dv-logo" @load="ajusterFeuille"></span>
            <p class="dv-tagline">Service Entretien &amp; Réparation Automobile</p>
            <h2 id="dv-modal-title" class="sr-only">Devis {{ devisOuvert.ref || `#${devisOuvert.id}` }}</h2>
          </div>
          <div class="dv-header-side">
            <div class="dv-doc-info">
              <p
                class="dv-doc-type"
                :class="{ 'is-ok': !devisOuvert.selectionPossible && ['Accepté', 'Facturé', 'Soldé'].includes(statutAffiche(devisOuvert)) }"
              >
                {{ devisOuvert.selectionPossible ? 'Devis / Facture Provisoire' : ['Accepté', 'Facturé', 'Soldé'].includes(statutAffiche(devisOuvert)) ? 'Devis Validé' : 'Devis' }}
              </p>
              <p><b>N° :</b> {{ devisOuvert.ref || `DV-${devisOuvert.id}` }}</p>
              <p><b>Date :</b> {{ formatDate(devisOuvert.date || devisOuvert.created_at) }}</p>
              <p>
                <b>Statut :</b>
                <span class="dv-doc-status" :class="{ 'is-ok': ['Accepté', 'Facturé', 'Soldé'].includes(statutAffiche(devisOuvert)) }">
                  {{ statutAffiche(devisOuvert) }}
                </span>
              </p>
            </div>
          </div>
          </header>

          <div class="dv-content">
          <p v-if="devisOuvert.selectionPossible" class="note">
            <i class="fa-solid fa-circle-info"></i>
            Décochez les prestations ou pièces que vous ne souhaitez pas retenir, puis enregistrez votre choix.
          </p>
          <p v-else-if="estSolde(devisOuvert)" class="note">
            <i class="fa-solid fa-circle-check"></i>
            Ce devis est entièrement soldé.
          </p>

          <section class="dv-infos" aria-label="Informations du client et du véhicule">
            <div class="dv-info-block">
              <h3><i class="fa-solid fa-user"></i> Client</h3>
              <p><b>Nom client :</b> {{ state.user.nomFamille }} {{ state.user.prenom }}</p>
              <p><b>Adresse :</b> {{ state.user.adresse || 'N/A' }}</p>
              <p><b>Téléphone :</b> {{ state.user.tel || 'N/A' }}</p>
              <p><b>Code équipe :</b> {{ devisOuvert.mecanicien_id || 'N/A' }}</p>
            </div>
            <div class="dv-info-block">
              <h3><i class="fa-solid fa-circle-info"></i> Divers</h3>
              <p><b>N° OT :</b> {{ devisOuvert.numero_ot || devisOuvert.id }}</p>
              <p><b>Immatriculation :</b> {{ devisOuvert.vehicule?.immatriculation || 'N/A' }}</p>
              <p><b>Marque :</b> {{ devisOuvert.vehicule?.marque || 'N/A' }}</p>
              <p><b>Type :</b> {{ devisOuvert.vehicule?.modele || 'N/A' }}</p>
              <p><b>Kilométrage :</b> {{ devisOuvert.kilometrage ?? 'N/A' }}</p>
            </div>
          </section>
          <div class="dv-vin"><b>N° Châssis :</b> <span>{{ devisOuvert.vehicule?.vin || 'N/A' }}</span></div>

          <div class="qwrap" tabindex="0" role="region" :aria-label="`Lignes du devis ${devisOuvert.ref || devisOuvert.id}`">
            <table class="qt" :class="{ 'no-chk': !devisOuvert.selectionPossible }">
              <caption class="sr-only">Prestations et pièces proposées, regroupées par famille</caption>
              <thead>
                <tr>
                  <th v-if="devisOuvert.selectionPossible" class="c-chk">
                    <span class="sr-only">Retenu</span>
                    <span class="print-choice-header">Choix Client</span>
                  </th>
                  <th v-else class="c-chk print-choice-column">Choix Client</th>
                  <th class="c-name">Désignation</th>
                  <th>Qté</th>
                  <th>PU net</th>
                  <th>Remise</th>
                  <th>TVA</th>
                  <th>Montant HT</th>
                </tr>
              </thead>
              <tbody v-for="groupe in groupesParFamille(devisOuvert)" :key="groupe.famille">
                <tr class="fam-row">
                  <th class="screen-table-cell" :colspan="devisOuvert.selectionPossible ? 7 : 6">
                    <i class="fa-solid fa-layer-group"></i>{{ groupe.famille }}
                    <small>{{ groupe.lignes.length }} ligne{{ groupe.lignes.length > 1 ? 's' : '' }}</small>
                  </th>
                  <th class="print-table-cell" colspan="7">
                    <i class="fa-solid fa-layer-group"></i>{{ groupe.famille }}
                    <small>{{ groupe.lignes.length }} ligne{{ groupe.lignes.length > 1 ? 's' : '' }}</small>
                  </th>
                </tr>
                <tr
                  v-for="ligne in groupe.lignes"
                  :key="ligne.id"
                  class="ql"
                  :class="{ off: devisOuvert.selectionPossible && !isSelected(devisOuvert, ligne) }"
                >
                  <td v-if="devisOuvert.selectionPossible" class="c-chk">
                    <label class="tick">
                      <input type="checkbox" :value="ligne.id" v-model="selections[devisOuvert.id]">
                      <span class="print-choice-status" :class="{ accepted: isSelected(devisOuvert, ligne) }">
                        {{ isSelected(devisOuvert, ligne) ? 'Accepté' : 'Refusé' }}
                      </span>
                      <span class="sr-only">Retenir {{ ligne.designation }}</span>
                    </label>
                  </td>
                  <td v-else class="c-chk print-choice-column">
                    <span class="print-choice-status" :class="{ accepted: isSelected(devisOuvert, ligne) }">
                      {{ isSelected(devisOuvert, ligne) ? 'Accepté' : 'Refusé' }}
                    </span>
                  </td>
                  <td class="c-name">
                    <strong>{{ ligne.designation }}</strong>
                    <small v-if="ligne.sous_famille || ligne.reference_piece">
                      <template v-if="ligne.sous_famille">{{ ligne.sous_famille }}</template>
                      <template v-if="ligne.reference_piece"><template v-if="ligne.sous_famille"> – </template>Réf. {{ ligne.reference_piece }}</template>
                    </small>
                  </td>
                  <td class="c-qty" data-l="Qté">{{ ligne.quantite }}</td>
                  <td class="c-pu" data-l="PU net">{{ f(ligne.pu_net) }}</td>
                  <td class="c-rem" data-l="Remise">{{ Number(ligne.remise || 0) }} %</td>
                  <td class="c-tva" data-l="TVA">
                    <span v-if="ligne.ne_pas_appliquer_tva" class="exo">Exonéré</span>
                    <template v-else>18 %</template>
                  </td>
                  <td class="c-ht">{{ f(ligne.montant_ht) }}</td>
                </tr>
              </tbody>
            </table>
          </div>

          <div class="quote-totals">
            <div><span>Total HT {{ devisOuvert.selectionPossible ? '(retenu)' : '(accepté)' }}</span><b>{{ f(totaux[devisOuvert.id].ht) }}</b></div>
            <div><span>Total remises</span><b>{{ f(totaux[devisOuvert.id].remises) }}</b></div>
            <div><span>TVA totale</span><b>{{ f(totaux[devisOuvert.id].tva) }}</b></div>
            <div>
              <span>Petite fourniture <span class="sm">{{ totaux[devisOuvert.id].manuel ? '(saisie)' : '(3 %)' }}</span></span>
              <b>{{ f(totaux[devisOuvert.id].pf) }}</b>
            </div>
            <div class="quote-grand-total"><span>Total TTC à payer</span><strong>{{ f(totaux[devisOuvert.id].ttc) }}</strong></div>
          </div>

          <div class="dv-condition">
            <b>NB :</b>
            <strong>PAYER UNE AVANCE DE 70% AVANT TRAVAUX</strong>
          </div>
          <div class="dv-warnings">
            <p><b>(*)</b> Ce devis est valable <strong>15 jours</strong> à compter de sa réception. Passé ce délai sans réaction de votre part, il ne sera plus valable et les prix des pièces pourront être révisés.</p>
            <p><b>(**)</b> Si, <strong>3 jours</strong> après la réception de ce devis, nous n'avons reçu aucune réponse de votre part et que votre véhicule se trouve toujours dans notre garage sous notre responsabilité, des frais de gardiennage de <strong>3 000 F CFA par jour</strong> vous seront facturés.</p>
          </div>
          <div class="dv-legal">
            <p>Siège : Yopougon Zone Industrielle &amp; Terminus 27 NCC : 1113876 J - RCCM : CI- ABJ-2012-B-5126</p>
            <p>Régime d'imposition : Taxe d'Etat de l'Entreprenant (TEE)</p>
            <p>Tel : 25 23 01 90 86 / 07 08 38 83 25 / 05 44 10 00 78 — E-mail : garagekagnan@gmail.com</p>
          </div>

          <p v-if="errors[devisOuvert.id]" class="err" role="alert"><i class="fa-solid fa-circle-exclamation"></i>{{ errors[devisOuvert.id] }}</p>
          </div>
        </section>
      </div>

      <footer v-if="devisOuvert.selectionPossible" class="dv-footer">
        <p>
          <b>{{ nbRetenues(devisOuvert) }} ligne{{ nbRetenues(devisOuvert) > 1 ? 's' : '' }}</b> retenue{{ nbRetenues(devisOuvert) > 1 ? 's' : '' }} sur {{ (devisOuvert.lignes || []).length }}.
          <span class="dv-footer-sub">Le montant définitif pourra être ajusté par le garage.</span>
        </p>
        <div class="dv-footer-right">
          <span class="dv-footer-total">{{ f(totaux[devisOuvert.id].ttc) }}</span>
          <button class="btn btn-primary" :disabled="submitting[devisOuvert.id]" @click="enregistrerChoix(devisOuvert)">
            <i class="fa-solid" :class="submitting[devisOuvert.id] ? 'fa-spinner fa-spin' : 'fa-check'"></i>
            {{ submitting[devisOuvert.id] ? 'Enregistrement…' : 'Enregistrer mon choix' }}
          </button>
        </div>
      </footer>
    </div>
  </div>
</template>

<style scoped>
/* ---------- Case à cocher ---------- */
.tick{
  display:inline-flex;
  align-items:center;
  justify-content:center;
  margin:0;
  cursor:pointer;
}
.tick input[type=checkbox]{
  flex:none;
  appearance:none;
  -webkit-appearance:none;
  display:inline-block;
  width:18px;
  height:18px;
  min-height:18px;
  margin:0;
  padding:0;
  border:2px solid #8a8d8f;
  border-radius:4px;
  background:#fff;
  box-shadow:none;
  transition:none;
  cursor:pointer;
}
.tick input[type=checkbox]:checked{
  border-color:#e11d48;
  background:#e11d48 url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16' fill='none' stroke='white' stroke-width='2.5' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M3.5 8.5l3 3 6-7'/%3E%3C/svg%3E") center/80% no-repeat;
}
.tick input[type=checkbox]:focus-visible{
  outline:2px solid #e11d48;
  outline-offset:2px;
}

/* ---------- Liste des devis ---------- */
.dv-summary{display:flex;flex-wrap:wrap;gap:.5rem;justify-content:flex-end}
.dv-list{display:grid;gap:.8rem}
.dv-item{
  position:relative;
  display:flex;
  align-items:center;
  gap:1rem;
  width:100%;
  padding:1rem 1.1rem;
  border:1px solid var(--line);
  border-radius:var(--rl, var(--r));
  background:#fff;
  color:var(--ink);
  text-align:left;
  cursor:pointer;
  transition:transform .15s ease,box-shadow .15s ease,border-color .15s ease;
}
.dv-item:hover{transform:translateY(-2px);border-color:var(--red);box-shadow:0 8px 22px rgba(11,15,25,.1)}
.dv-item:focus-visible{outline:2px solid var(--red);outline-offset:2px}
.dv-item.pending{border-left:4px solid #f59e0b}

.dv-icon{display:grid;place-items:center;flex:none;width:48px;height:48px;border-radius:14px;font-size:1.2rem}
.tone-ok{background:#dcfce7;color:#166534}
.tone-no{background:#ffe4e6;color:#9f1239}
.tone-wait{background:#fef3c7;color:#92400e}

.dv-main{display:grid;gap:.25rem;min-width:0;flex:1}
.dv-title{display:flex;align-items:center;flex-wrap:wrap;gap:.5rem;font-size:1.05rem}
.dv-flag{padding:.15rem .55rem;border-radius:999px;background:#fef3c7;color:#92400e;font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.04em}
.dv-obj{color:var(--ink);opacity:.85;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.dv-meta{display:flex;flex-wrap:wrap;gap:.3rem 1rem;color:var(--mut);font-size:.84rem}
.dv-meta i{margin-right:.35rem}

.dv-side{display:grid;justify-items:end;gap:.45rem;flex:none}
.dv-amount{font-size:1.15rem;font-weight:800;white-space:nowrap}
.dv-arrow{flex:none;color:var(--mut);transition:transform .15s ease,color .15s ease}
.dv-item:hover .dv-arrow{transform:translateX(3px);color:var(--red)}

/* ---------- Modal ---------- */
.dv-modal{position:fixed;inset:0;z-index:100;display:grid;grid-template-rows:auto minmax(0,1fr) auto;gap:.45rem;padding:.5rem 1rem;background:#e5e7eb;overflow:hidden}
.dv-toolbar{display:flex;align-items:center;justify-content:space-between;gap:.75rem;min-height:44px}
.dv-toolbar-actions{display:flex;flex-wrap:wrap;justify-content:flex-end;gap:.5rem}
.dv-tool-btn{display:inline-flex;align-items:center;justify-content:center;gap:.45rem;min-height:40px;padding:0 .9rem;border:1px solid #d1d5db;border-radius:.5rem;background:#fff;color:#111827;font:600 .84rem 'Barlow',sans-serif;cursor:pointer}
.dv-tool-btn:hover{border-color:#111827}
.dv-tool-btn.primary{border-color:#111827;background:#111827;color:#fff}
.dv-tool-btn:disabled{opacity:.65;cursor:wait}
.dv-preview-stage{display:flex;min-width:0;min-height:0;align-items:center;justify-content:center;overflow:hidden;padding:.25rem}
.dv-modal.pdf-exporting,.dv-modal.pdf-exporting .dv-preview-stage{overflow:visible}
.dv-box{
  display:block;
  width:min(210mm,calc(100vw - 32px));
  max-height:none;
  overflow:visible;
  border:1px solid #d1d5db;
  border-radius:.4rem;
  background:#fff;
  box-shadow:var(--sh);
}

.dv-header{position:relative;display:flex;align-items:flex-start;justify-content:space-between;gap:1rem;padding:1rem 1.25rem;border-bottom:2px solid #111827;background:#fff}
.dv-header-main{min-width:0}
.dv-logo{display:block;width:auto;height:64px;object-fit:contain;object-position:left}
.dv-tagline{margin-top:.15rem;color:#6b7280;font-size:.75rem;font-weight:500}
.dv-header-side{display:flex;align-items:flex-start;gap:.6rem;flex:none}
.dv-doc-info{min-width:220px;padding:.45rem;border:2px solid #111827;border-radius:.65rem;background:#f9fafb;text-align:right;font-size:.72rem;line-height:1.4}
.dv-doc-info p{margin:0}
.dv-doc-type{margin-bottom:.2rem!important;padding:.15rem .4rem;background:#e5e7eb;text-align:center;font-weight:700;text-transform:uppercase;letter-spacing:.04em}
.dv-doc-type.is-ok{background:#dcfce7;color:#166534}
.dv-doc-status{color:var(--red);font-weight:700;text-transform:capitalize}
.dv-doc-status.is-ok{color:#15803d}
.dv-content{display:grid;gap:.75rem;align-content:start;overflow:visible;padding:1rem 1.25rem}
.dv-infos{display:grid;grid-template-columns:1fr 1fr;border:1px solid #111827;border-radius:.5rem;overflow:hidden;font-size:.72rem;line-height:1.35}
.dv-info-block{min-width:0;padding:.5rem .65rem}
.dv-info-block+.dv-info-block{border-left:1px solid #111827}
.dv-info-block h3{display:flex;align-items:center;gap:.4rem;margin:0 0 .3rem;padding:.2rem .35rem;background:#f3f4f6;color:#111827;font:700 .72rem 'Barlow',sans-serif;text-decoration:underline;text-transform:uppercase;letter-spacing:.04em}
.dv-info-block h3 i{color:#6b7280}
.dv-info-block p{margin:.12rem 0;overflow-wrap:anywhere}
.dv-vin{margin-top:-.75rem;padding:.3rem .65rem;border:1px solid #111827;border-top:0;border-radius:0 0 .5rem .5rem;background:#f9fafb;font-size:.72rem}
.dv-vin span{font-family:monospace}
.dv-condition{padding:.45rem .6rem;border:1px solid #fecdd3;border-radius:.5rem;background:#fff1f2;color:#111827;font-size:.72rem}
.dv-condition b{display:block;margin-bottom:.1rem;color:var(--red);text-decoration:underline;text-transform:uppercase}
.dv-warnings{display:grid;gap:.25rem;color:#374151;font-size:.65rem;line-height:1.35}
.dv-warnings b{color:var(--red)}
.dv-legal{padding-top:.35rem;border-top:1px solid #d1d5db;color:#6b7280;text-align:center;font-size:.58rem;line-height:1.35}
.dv-legal p{margin:.08rem 0}
.print-choice-header,.print-choice-status,.print-choice-column,.print-table-cell{display:none}
.dv-modal.pdf-exporting .print-choice-header{display:block}
.dv-modal.pdf-exporting .print-choice-status{display:inline-flex;padding:.1rem .35rem;border-radius:.25rem;background:#ffe4e6;color:#9f1239;font-weight:700}
.dv-modal.pdf-exporting .print-choice-status.accepted{background:#dcfce7;color:#166534}
.dv-modal.pdf-exporting .print-choice-column,.dv-modal.pdf-exporting .print-table-cell{display:table-cell}
.dv-modal.pdf-exporting .screen-table-cell{display:none}
.dv-modal.pdf-exporting .tick input{display:none}
.dv-modal.pdf-exporting .tick{width:auto;height:auto}
.dv-modal.pdf-exporting .qt{display:table!important;width:100%!important;border-collapse:collapse!important;font-size:.72rem!important;line-height:1.2!important}
.dv-modal.pdf-exporting .qt thead{display:table-header-group!important}
.dv-modal.pdf-exporting .qt tbody{display:table-row-group!important;margin:0!important;overflow:visible!important;border:0!important}
.dv-modal.pdf-exporting .qt tr{display:table-row!important;padding:0!important;border:0!important}
.dv-modal.pdf-exporting .qt th,.dv-modal.pdf-exporting .qt td{display:table-cell!important;padding:.2rem .3rem!important;border:1px solid #111827!important;white-space:normal!important}
.dv-modal.pdf-exporting .qt .fam-row th{background:#e5e7eb!important;color:#111827!important;font-size:.65rem!important}
.dv-modal.pdf-exporting .qt .c-name{width:auto!important;min-width:0!important;text-align:left!important}

.dv-footer{
  display:flex;
  align-items:center;
  justify-content:space-between;
  gap:.75rem;
  width:min(210mm,calc(100vw - 32px));
  margin:0 auto;
  padding:.55rem 1rem;
  border:1px solid #d1d5db;
  border-radius:.5rem;
  border-top:1px solid var(--line);
  background:#fff;
  box-shadow:0 -6px 18px rgba(11,15,25,.06);
}
.dv-footer p{margin:0;line-height:1.4}
.dv-footer-sub{display:block;color:var(--mut);font-size:.84rem}
.dv-footer-right{display:flex;align-items:center;gap:1rem;flex:none}
.dv-footer-total{font-size:1.25rem;font-weight:800;white-space:nowrap}

/* ---------- Mobile ---------- */
@media(max-width:700px){
  .dv-item{flex-wrap:wrap}
  .dv-main{flex-basis:calc(100% - 100px)}
  .dv-side{order:3;width:100%;grid-auto-flow:column;justify-content:space-between;align-items:center;padding-top:.7rem;border-top:1px dashed var(--line)}
  .dv-arrow{display:none}
  .dv-modal{gap:.3rem;padding:.35rem}
  .dv-toolbar{align-items:flex-start}
  .dv-toolbar-actions{gap:.3rem}
  .dv-tool-btn{min-height:36px;padding:0 .55rem;font-size:.75rem}
  .dv-box{border-radius:.3rem}
  .dv-header{display:grid;grid-template-columns:1fr;padding:.65rem .8rem}
  .dv-content{gap:.45rem;padding:.6rem .8rem}
  .dv-footer{width:100%;padding:.4rem .55rem}
  .dv-header h2{font-size:1.35rem}
  .dv-header-side{width:100%;margin-top:.5rem}
  .dv-doc-info{width:100%;min-width:0;text-align:left}
  .dv-infos{grid-template-columns:1fr}
  .dv-info-block+.dv-info-block{border-top:1px solid #111827;border-left:0}
  .dv-footer{flex-direction:row;align-items:center;gap:.6rem;padding:.55rem .7rem}
  .dv-footer p{font-size:.8rem}
  .dv-footer-sub{display:none}
  .dv-footer-right{display:grid;justify-items:end;gap:.25rem}
  .dv-footer-total{font-size:1rem}
  .dv-footer-right .btn{min-height:40px;padding:0 .7rem;font-size:.82rem;white-space:nowrap}
}

@media print{
  @page{size:A4 portrait;margin:8mm}
  :global(html),:global(body){height:auto!important;overflow:visible!important;background:#fff!important;-webkit-print-color-adjust:exact;print-color-adjust:exact}
  .dv-modal{position:static;display:block;overflow:visible;padding:0;background:#fff}
  .dv-toolbar,.dv-footer{display:none!important}
  .dv-preview-stage{display:block;overflow:visible;padding:0}
  .dv-box{width:100%!important;max-width:none!important;margin:0!important;overflow:visible!important;border:0!important;border-radius:0!important;box-shadow:none!important;zoom:1!important}
  .dv-content{display:block;overflow:visible;padding:.5rem 0}
  .dv-content>*{margin-bottom:.55rem}
  .print-choice-header{display:block}
  .print-choice-status{display:inline-flex;padding:.1rem .35rem;border-radius:.25rem;background:#ffe4e6;color:#9f1239;font-weight:700}
  .print-choice-status.accepted{background:#dcfce7;color:#166534}
  .print-choice-column,.print-table-cell{display:table-cell}
  .screen-table-cell{display:none}
  .dv-modal .c-chk{width:64px}
  .dv-modal .tick input{display:none}
  .dv-modal .qt{display:table!important;width:100%!important;border-collapse:collapse!important;font-size:.72rem!important;line-height:1.2!important}
  .dv-modal .qt thead{display:table-header-group!important}
  .dv-modal .qt tbody{display:table-row-group!important;margin:0!important;overflow:visible!important;border:0!important}
  .dv-modal .qt tr{display:table-row!important;padding:0!important;border:0!important}
  .dv-modal .qt th,.dv-modal .qt td{display:table-cell!important;padding:.2rem .3rem!important;border:1px solid #111827!important;white-space:normal!important}
  .dv-modal .qt .fam-row th{background:#e5e7eb!important;color:#111827!important;font-size:.65rem!important}
  .dv-modal .qt .c-name{width:auto!important;min-width:0!important;text-align:left!important}
  .print-choice-status{padding:.1rem .35rem;border-radius:.25rem;background:#ffe4e6;color:#9f1239;font-weight:700}
  .print-choice-status.accepted{background:#dcfce7;color:#166534}
  :global(.ec .sidebar),:global(.ec .appbar),:global(.ec .tabbar),:global(.ec .toast),:global(.ec .view .card){display:none!important}
  :global(.ec .main),:global(.ec .view){max-width:none!important;margin:0!important;padding:0!important;background:#fff!important}
}
</style>