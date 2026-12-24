<!-- SPDX-FileCopyrightText: 2026 DowarDev -->
<!-- SPDX-License-Identifier: AGPL-3.0-only -->

<template>
  <ion-page>
    <ion-header>
      <ion-toolbar>
        <ion-title>Issues</ion-title>
        <ion-buttons slot="end">
          <ion-button @click="goToErrors">
            <ion-icon slot="icon-only" :icon="listOutline" />
          </ion-button>
        </ion-buttons>
      </ion-toolbar>
    </ion-header>

    <ion-content>
      <!--
        The filters have one owner: the parent applies the change of
        the filters. A second binding of the same event would write the
        filters of the list a second time.
      -->
      <IssueFilters :model-value="filters" :hide-project="!!props.projectId" @update:modelValue="handleFiltersChange" />

      <div v-if="issuesStore.loading && issuesStore.list.length === 0" class="ion-text-center ion-padding">
        <ion-spinner name="crescent" />
        <p>Cargando issues...</p>
      </div>

      <template v-else>
        <!--
          A failed request does not take the issues that are already
          loaded off the screen: the failure is told apart from them, and
          the admin can retry without losing the list.
        -->
        <div v-if="issuesStore.listError" class="ion-text-center ion-padding">
          <ion-icon :icon="alertCircleOutline" size="large" color="danger" />
          <p>{{ issuesStore.listError }}</p>
          <ion-button fill="outline" @click="loadPage(issuesStore.failedListCursor)">
            Reintentar
          </ion-button>
        </div>

        <ion-list v-if="issuesStore.list.length === 0 && !issuesStore.listError" lines="none">
          <ion-item>
            <ion-label class="ion-text-center">
              <ion-icon :icon="bugOutline" size="large" color="medium" />
              <h2>No hay issues</h2>
              <p>{{ filters.project_id ? 'Para este proyecto' : 'En todos los proyectos' }}</p>
            </ion-label>
          </ion-item>
        </ion-list>

        <ion-list v-else-if="issuesStore.list.length > 0" lines="full">
          <IssueListItem
            v-for="issue in issuesStore.list"
            :key="issue.id"
            :issue="issue"
          />
        </ion-list>
      </template>

      <div v-if="issuesStore.nextCursor || issuesStore.prevCursor" class="ion-text-center ion-padding">
        <ion-button
          fill="clear"
          @click="loadPage(issuesStore.prevCursor ?? undefined)"
          :disabled="!issuesStore.prevCursor || issuesStore.loading"
        >
          <ion-icon slot="start" :icon="chevronBackOutline" />
          Anterior
        </ion-button>
        <span class="ion-padding-horizontal">{{ issuesStore.list.length }} issues</span>
        <ion-button
          fill="clear"
          @click="loadPage(issuesStore.nextCursor ?? undefined)"
          :disabled="!issuesStore.nextCursor || issuesStore.loading"
        >
          Siguiente
          <ion-icon slot="end" :icon="chevronForwardOutline" />
        </ion-button>
      </div>
    </ion-content>
  </ion-page>
</template>

<script setup lang="ts">
import {
  IonButton,
  IonButtons,
  IonContent,
  IonHeader,
  IonIcon,
  IonItem,
  IonLabel,
  IonList,
  IonPage,
  IonSpinner,
  IonTitle,
  IonToolbar,
  useIonRouter,
} from '@ionic/vue';
import { onMounted, watch, ref } from 'vue';
import { alertCircleOutline, bugOutline, chevronBackOutline, chevronForwardOutline, listOutline } from 'ionicons/icons';
import { useIssuesStore } from '@/stores/issues';
import IssueListItem from '@/components/IssueListItem.vue';
import IssueFilters from '@/components/IssueFilters.vue';
import type { IssueFilters as IssueFiltersType } from '@/types';

const issuesStore = useIssuesStore();
const ionRouter = useIonRouter();

const filters = ref<IssueFiltersType>({
  level: undefined,
  status: undefined,
  search: undefined,
  project_id: undefined,
  sort: 'last_seen_at',
});

function handleFiltersChange(newFilters: IssueFiltersType): void {
  // A list scoped to a project stays scoped: a filter change cannot
  // take the admin to the issues of another project.
  const applied = props.projectId
    ? { ...newFilters, project_id: props.projectId }
    : newFilters;
  filters.value = applied;
  // The request reads the filters of the store: the change of a filter
  // has to reach the store before the page is fetched.
  issuesStore.setFilters(applied);
  loadPage();
}

interface Props {
  projectId?: number;
}

const props = defineProps<Props>();

onMounted(() => {
  // The scope of the view wins: a list scoped to a project asks for
  // that project, and the global list asks for every one.
  filters.value = { ...filters.value, project_id: props.projectId };
  // The list is sorted by the last seen by default, and the request
  // says it: the sort of the filters is part of the query.
  // The filters of the store are replaced, not merged: the store
  // outlives the view, and a filter of a previous visit would be sent
  // while the controls show the defaults.
  issuesStore.replaceFilters({ ...filters.value });
  loadPage();
});

watch(() => props.projectId, (newId) => {
  filters.value = { ...filters.value, project_id: newId };
  issuesStore.replaceFilters({ ...filters.value });
  loadPage();
});

async function loadPage(cursor?: string): Promise<void> {
  try {
    await issuesStore.fetchPage(cursor);
  } catch {
    // The error message is already in the store: the view shows it.
  }
}

function goToErrors(): void {
  ionRouter.push('/errors');
}
</script>
