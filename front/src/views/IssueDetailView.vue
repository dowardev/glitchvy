<!-- SPDX-FileCopyrightText: 2026 DowarDev -->
<!-- SPDX-License-Identifier: AGPL-3.0-only -->

<template>
  <ion-page>
    <ion-header>
      <ion-toolbar>
        <ion-buttons slot="start">
          <ion-back-button default-href="/issues" />
        </ion-buttons>
        <ion-title>Detalle del issue</ion-title>
        <ion-buttons slot="end" v-if="detail">
          <ion-button @click="refresh">
            <ion-icon slot="icon-only" :icon="refreshOutline" />
          </ion-button>
        </ion-buttons>
      </ion-toolbar>
    </ion-header>

    <ion-content>
      <div v-if="issuesStore.detailLoading && !detail" class="ion-text-center ion-padding">
        <ion-spinner name="crescent" />
        <p>Cargando detalle...</p>
      </div>

      <div v-else-if="issuesStore.error && !detail" class="ion-text-center ion-padding">
        <ion-icon :icon="alertCircleOutline" size="large" color="danger" />
        <p>{{ issuesStore.error }}</p>
        <ion-button fill="outline" @click="loadDetail">Reintentar</ion-button>
      </div>

      <template v-else-if="detail">
        <div v-if="issuesStore.error" class="ion-text-center ion-padding">
          <ion-icon :icon="alertCircleOutline" size="large" color="danger" />
          <p>{{ issuesStore.error }}</p>
        </div>

        <ion-card>
          <ion-card-header>
            <ion-card-title>{{ detail.title }}</ion-card-title>
            <ion-card-subtitle>{{ detail.type }}</ion-card-subtitle>
            <div class="ion-margin-top">
              <ion-badge :color="levelColor" class="ion-margin-end">{{ detail.level }}</ion-badge>
              <ion-badge :color="statusColor">{{ detail.status }}</ion-badge>
            </div>
          </ion-card-header>
          <ion-card-content>
            <p><ion-text color="medium">Primera vez:</ion-text> {{ formatDate(detail.first_seen_at) }}</p>
            <p><ion-text color="medium">Última vez:</ion-text> {{ formatDate(detail.last_seen_at) }}</p>
            <p><ion-text color="medium">Eventos:</ion-text> {{ detail.count }}</p>
            <p><ion-text color="medium">Usuarios afectados:</ion-text> {{ detail.users_affected }}</p>
            <p v-if="detail.project"><ion-text color="medium">Proyecto:</ion-text> {{ detail.project.name }}</p>
            <p class="ion-margin-top">
              <ion-text color="medium">Fingerprint:</ion-text>
              <ion-text class="fingerprint">{{ detail.fingerprint }}</ion-text>
            </p>

            <ion-list inset class="ion-margin-top">
              <ion-item>
                <ion-select
                  :key="statusAttempt"
                  label="Estado"
                  label-placement="stacked"
                  :value="detail.status"
                  @ionChange="handleStatusChange"
                  interface="popover"
                >
                  <ion-select-option value="open">Abierto</ion-select-option>
                  <ion-select-option value="in_progress">En progreso</ion-select-option>
                  <ion-select-option value="resolved">Resuelto</ion-select-option>
                  <ion-select-option value="ignored">Ignorado</ion-select-option>
                  <ion-select-option value="archived">Archivado</ion-select-option>
                </ion-select>
              </ion-item>
            </ion-list>
          </ion-card-content>
        </ion-card>

        <ion-list-header>
          <ion-label>Eventos ({{ detail.events.length }})</ion-label>
        </ion-list-header>
        <ion-note v-if="detail.events_truncated" class="ion-margin-horizontal">
          Se muestran los últimos {{ detail.events.length }} eventos del issue.
        </ion-note>

        <ion-list v-if="detail.events.length === 0" lines="none">
          <ion-item>
            <ion-label class="ion-text-center">
              <p class="ion-text-muted">Este issue no tiene eventos</p>
            </ion-label>
          </ion-item>
        </ion-list>

        <template v-else>
          <!--
            The latest event of the group is expanded: its stack trace
            and its context are visible without a click, because that is
            what the admin came for.
          -->
          <ion-card v-if="latestEvent">
            <ion-card-header>
              <ion-card-title>{{ latestEvent.message }}</ion-card-title>
              <ion-card-subtitle>
                {{ latestEvent.environment || 'entorno desconocido' }} · {{ formatDate(latestEvent.last_seen_at) }}
              </ion-card-subtitle>
            </ion-card-header>
            <ion-card-content>
              <ion-item button lines="none" class="ion-margin-top" @click="goToEvent(latestEvent.id)">
                <ion-icon slot="start" :icon="openOutline" />
                <ion-label>Ver el evento</ion-label>
              </ion-item>

              <p class="ion-margin-top"><ion-text color="medium">Stack Trace</ion-text></p>
              <pre v-if="latestEvent.stack_trace" class="stack-trace">{{ latestEvent.stack_trace }}</pre>
              <p v-else class="ion-text-muted">No hay stack trace disponible</p>

              <p class="ion-margin-top"><ion-text color="medium">Contexto</ion-text></p>
              <pre v-if="hasContext(latestEvent.context)" class="json-display">{{ formatJson(latestEvent.context) }}</pre>
              <p v-else class="ion-text-muted">Sin contexto adicional</p>
            </ion-card-content>
          </ion-card>

          <ion-accordion-group v-if="olderEvents.length > 0" value="older">
            <ion-accordion value="older">
              <ion-item slot="header">
                <ion-label>Eventos anteriores ({{ olderEvents.length }})</ion-label>
              </ion-item>
              <div slot="content" class="ion-padding">
                <ion-list lines="full">
                  <ion-item v-for="event in olderEvents" :key="event.id" button @click="goToEvent(event.id)">
                    <ion-label>
                      <h3>{{ event.message }}</h3>
                      <p>{{ event.environment || 'entorno desconocido' }} · {{ formatDate(event.last_seen_at) }}</p>
                    </ion-label>
                  </ion-item>
                </ion-list>
              </div>
            </ion-accordion>
          </ion-accordion-group>
        </template>
      </template>
    </ion-content>
  </ion-page>
</template>

<script setup lang="ts">
import {
  IonAccordion,
  IonAccordionGroup,
  IonBackButton,
  IonBadge,
  IonButton,
  IonButtons,
  IonCard,
  IonCardContent,
  IonCardHeader,
  IonCardSubtitle,
  IonCardTitle,
  IonContent,
  IonHeader,
  IonIcon,
  IonItem,
  IonLabel,
  IonList,
  IonListHeader,
  IonNote,
  IonPage,
  IonSelect,
  IonSelectOption,
  IonSpinner,
  IonText,
  IonTitle,
  IonToolbar,
  useIonRouter,
} from '@ionic/vue';
import { onMounted, watch, computed, ref } from 'vue';
import { alertCircleOutline, openOutline, refreshOutline } from 'ionicons/icons';
import { useIssuesStore } from '@/stores/issues';
import type { IssueStatus } from '@/types';

interface Props {
  /** Route param, handed over by the router outlet as a prop. */
  id: string;
}

const props = defineProps<Props>();
const issuesStore = useIssuesStore();
const ionRouter = useIonRouter();

const issueId = computed(() => Number(props.id));

/**
 * The number of the attempts to change the status.
 *
 * A rejected change leaves the select in the status the admin chose,
 * and the detail in the status of the issue. The select is recreated
 * so it goes back to the real status.
 */
const statusAttempt = ref(0);

/**
 * The detail of the issue of the route, and nothing else.
 *
 * The store keeps the last issue it loaded, so a load that fails would
 * otherwise show the previous issue under the id of the new one.
 */
const detail = computed(() => {
  const loaded = issuesStore.detail;

  return loaded && loaded.id === issueId.value ? loaded : null;
});

/** The events arrive newest first: the first one is the latest. */
const latestEvent = computed(() => detail.value?.events[0] ?? null);
const olderEvents = computed(() => detail.value?.events.slice(1) ?? []);

const levelColor = computed(() => {
  if (!detail.value) return 'medium';
  switch (detail.value.level) {
    case 'critical':
    case 'error':
      return 'danger';
    case 'warning':
      return 'warning';
    case 'info':
      return 'primary';
    default:
      return 'medium';
  }
});

const statusColor = computed(() => {
  if (!detail.value) return 'medium';
  switch (detail.value.status) {
    case 'open':
      return 'danger';
    case 'in_progress':
      return 'warning';
    case 'resolved':
      return 'success';
    default:
      return 'medium';
  }
});

onMounted(() => {
  loadDetail();
});

watch(issueId, () => {
  // The issue of the previous route is dropped: the view must not
  // show it while the new one loads, nor after the load fails.
  issuesStore.clearDetail();
  loadDetail();
});

async function loadDetail(): Promise<void> {
  if (issueId.value) {
    try {
      await issuesStore.loadDetail(issueId.value);
    } catch {
      // The error message is already in the store: the view shows it.
    }
  }
}

async function handleStatusChange(event: CustomEvent): Promise<void> {
  const newStatus = event.detail.value as IssueStatus;
  if (detail.value && newStatus !== detail.value.status) {
    try {
      await issuesStore.setStatus(detail.value.id, newStatus);
    } catch {
      // The message of the failure stays in the store: the view shows
      // it. The detail is not reloaded, because the reload would erase
      // the message the admin has to read.
      statusAttempt.value += 1;
    }
  }
}

function hasContext(context: Record<string, unknown> | undefined): boolean {
  return !!context && Object.keys(context).length > 0;
}

function formatDate(dateStr: string): string {
  return new Date(dateStr).toLocaleString();
}

function formatJson(obj: Record<string, unknown>): string {
  return JSON.stringify(obj, null, 2);
}

function goToEvent(eventId: number): void {
  ionRouter.push(`/errors/${eventId}`);
}

async function refresh(): Promise<void> {
  await loadDetail();
}
</script>

<style scoped>
.fingerprint {
  word-break: break-all;
}
</style>
