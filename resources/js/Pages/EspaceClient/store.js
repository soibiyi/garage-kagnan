import { reactive } from 'vue'
import axios from 'axios'
import { estInterventionTerminee } from './sections/statuts.js'

export const BASE = '/espace-client'
export const ROUTES = { home: BASE, dashboard: BASE + '/tableau-de-bord' }
export const ETAPES = ['Réception sur parc', 'Diagnostic atelier', 'Validation du devis', 'Réparation en cours', 'Contrôle qualité', 'Prêt à être restitué']
export const state = reactive({ user: null, toasts: [], annoncesErreur: '' })

export const fcfa = amount => Math.round(Number(amount || 0)).toLocaleString('fr-FR') + ' FCFA'
export const go = section => { window.location.hash = section }

const statutDevis = {
  en_attente: 'En attente',
  accepte: 'Accepté',
  valide: 'Accepté',
  refuse: 'Refusé',
}

function statutAffiche(intervention, devis = intervention?.devis) {
  if (!['accepte', 'valide'].includes(devis?.statut)) {
    return statutDevis[devis?.statut] || devis?.statut || 'En attente'
  }

  const facture = devis?.facture
    || (!devis?.is_complementaire ? intervention?.facture : null)
  if (!facture) {
    return statutDevis[devis?.statut] || devis?.statut || 'En attente'
  }

  const total = Number(facture.montant_total || 0)
  const paye = Number(facture.montant_paye || 0)

  if (total > 0 && paye >= total) {
    return 'Soldé'
  }

  return 'Facturé'
}

function mapClient(client) {
  const vehicles = client.vehicules.map(vehicule => ({
    id: vehicule.id,
    marque: vehicule.marque || '',
    modele: `${vehicule.marque || ''} ${vehicule.modele || ''}`.trim() || 'Véhicule',
    modele_court: vehicule.modele || '',
    immat: vehicule.immatriculation,
    vin: vehicule.vin || '',
    expiration_assurance: vehicule.expiration_assurance,
    expiration_sicta: vehicule.expiration_sicta,
    kilometrage: vehicule.kilometrage ?? vehicule.interventions[0]?.kilometrage ?? null,
    reparations_externes: vehicule.reparations_externes || [],
  }))
  const interventions = client.vehicules.flatMap(vehicule =>
    vehicule.interventions.map(intervention => ({
      ...intervention,
      vehicule: {
        id: vehicule.id,
        marque: vehicule.marque || '',
        modele: `${vehicule.marque || ''} ${vehicule.modele || ''}`.trim() || 'Véhicule',
        modele_court: vehicule.modele || '',
        immat: vehicule.immatriculation,
        vin: vehicule.vin || '',
      },
      facture: intervention.facture ? {
        ...intervention.facture,
        paiements: intervention.facture.paiements || [],
      } : null,
      factures: (intervention.factures || []).map(facture => ({
        ...facture,
        montant_total: Number(facture.montant_total || 0),
        montant_paye: Number(facture.montant_paye || 0),
        paiements: facture.paiements || [],
      })),
    }))
  )
  interventions.sort((a, b) => new Date(b.date_reception || 0) - new Date(a.date_reception || 0))
  const devis = interventions.flatMap(intervention =>
    [intervention.devis, ...(intervention.devis_complementaires || [])]
      .filter(Boolean)
      .map(devisIntervention => {
        const lignes = devisIntervention.lignes.map(line => ({
          ...line,
          quantite: Number(line.quantite),
          pu_net: Number(line.pu_net),
          remise: Number(line.remise),
          montant_ht: Number(line.montant_ht),
          montant_ttc: Number(line.montant_ttc),
        }))

        return {
          id: devisIntervention.id,
          ref: `DV-${String(devisIntervention.id).padStart(6, '0')}`,
          isComplementaire: Boolean(devisIntervention.is_complementaire),
          date: devisIntervention.created_at,
          objet: `${intervention.vehicule.modele || ''}`.trim() || 'Intervention atelier',
          statut: statutAffiche(intervention, devisIntervention),
          facture: devisIntervention.facture ? {
            ...devisIntervention.facture,
            montant_total: Number(devisIntervention.facture.montant_total || 0),
            montant_paye: Number(devisIntervention.facture.montant_paye || 0),
            paiements: devisIntervention.facture.paiements || [],
          } : null,
          lignes,
          petite_fourniture_active: devisIntervention.petite_fourniture_active,
          petite_fourniture_montant: devisIntervention.petite_fourniture_montant === null
            ? null
            : Number(devisIntervention.petite_fourniture_montant),
          numero_ot: intervention.numero_ot,
          vehicule: {
            immatriculation: intervention.vehicule.immat || '',
            marque: intervention.vehicule.marque || '',
            modele: intervention.vehicule.modele_court || '',
            vin: intervention.vehicule.vin || '',
          },
          kilometrage: intervention.kilometrage,
          mecanicien_id: intervention.mecanicien_id,
          selectionPossible: devisIntervention.statut === 'en_attente'
            && (intervention.statut === 'attente_accord'
              || (intervention.statut === 'accepte'
                && !devisIntervention.facture?.paiements?.length)),
        }
      })
  )

  const activeIntervention = interventions.find(({ statut }) => !estInterventionTerminee(statut) && statut !== 'annule')
  const lastIntervention = interventions[0]

  return {
    id: client.id,
    identifier: client.identifier,
    nom: `${client.prenom} ${client.nom}`.trim(),
    prenom: client.prenom,
    nomFamille: client.nom,
    tel: client.telephone,
    email: client.email || '',
    chargeClient: client.charge_client || null,
    adresse: client.adresse || '',
    siege: client.siege?.nom || client.siege?.code || '',
    demandes: client.demandes || [],
    annonces: client.annonces || [],
    vehicules: vehicles,
    interventions,
    devis,
    reparations: interventions
      .filter(({ statut }) => estInterventionTerminee(statut))
      .map(intervention => ({
        date: intervention.date_reception,
        objet: intervention.numero_ot || 'Intervention atelier',
        lieu: 'Garage Kagnan',
        montant: intervention.factures?.length
          ? intervention.factures.reduce((total, facture) => total + Number(facture.montant_total || 0), 0)
          : Number(intervention.facture?.montant_total || intervention.devis?.montant_total_ttc || 0),
      })),
    suivi: {
      actif: Boolean(activeIntervention),
      statut: activeIntervention?.statut || null,
      objet: activeIntervention?.numero_ot || 'Intervention atelier',
    },
    dernierKilometrage: lastIntervention?.kilometrage ?? null,
  }
}

export async function refreshAnnouncements() {
  if (!state.user) return

  try {
    const { data } = await axios.get(`${BASE}/api/notifications`)
    state.user.annonces = data.notifications
    state.annoncesErreur = ''
  } catch (error) {
    state.annoncesErreur = error.response?.data?.message || 'Impossible de charger les messages du garage.'
  }
}

export async function loadSession() {
  try {
    const { data } = await axios.get(`${BASE}/api/me`)
    state.user = mapClient(data.client)
    state.annoncesErreur = ''
    return true
  } catch (error) {
    state.user = null
    if (error.response?.status !== 401 && error.response?.status !== 423) throw error
    return false
  }
}

export async function logout() {
  await axios.post(`${BASE}/deconnexion`)
  state.user = null
  window.location.href = ROUTES.home
}

export function toast(message) {
  const id = Date.now() + Math.random()
  state.toasts.push({ id, t: message })
  setTimeout(() => {
    state.toasts = state.toasts.filter(item => item.id !== id)
  }, 3500)
}
