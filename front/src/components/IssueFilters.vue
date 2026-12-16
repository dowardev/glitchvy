<!-- SPDX-FileCopyrightText: 2026 DowarDev -->
<!-- SPDX-License-Identifier: AGPL-3.0-only -->

<template>
  <!--
    ion-toolbar is page chrome (header/footer), not a content wrapper,
    so the filter controls live in a plain div with the stock
    `ion-padding` utility.
  -->
  <div class="ion-padding">
    <ion-row>
      <ion-col size="12" size-md="4">
        <ion-select v-model="localFilters.level" placeholder="Nivel" @ionChange="emitFilters">
          <ion-select-option value="debug">Debug</ion-select-option>
          <ion-select-option value="info">Info</ion-select-option>
          <ion-select-option value="warning">Warning</ion-select-option>
          <ion-select-option value="error">Error</ion-select-option>
          <ion-select-option value="critical">Critical</ion-select-option>
        </ion-select>
      </ion-col>

      <ion-col size="12" size-md="4">
        <ion-select v-model="localFilters.status" placeholder="Estado" @ionChange="emitFilters">
          <ion-select-option value="open">Abierto</ion-select-option>
          <ion-select-option value="in_progress">En progreso</ion-select-option>
          <ion-select-option value="resolved">Resuelto</ion-select-option>
          <ion-select-option value="ignored">Ignorado</ion-select-option>
          <ion-select-option value="archived">Archivado</ion-select-option>
        </ion-select>
      </ion-col>

      <ion-col v-if="!hideProject" size="12" size-md="4">
        <ion-select :value="projectValue" placeholder="Proyecto" @ionChange="handleProjectChange">
          <ion-select-option value="">Todos los proyectos</ion-select-option>
          <ion-select-option v-for="project in projectsStore.list" :key="project.id" :value="String(project.id)">
            {{ project.name }}
          </ion-select-option>
        </ion-select>
      </ion-col>

      <ion-col size="12" size-md="4">
        <ion-input
          v-model="localFilters.search"
          placeholder="Buscar título o tipo..."
          clear-input
          @ionInput="debouncedEmit"
        />
      </ion-col>

      <ion-col size="12" size-md="4">
        <ion-select v-model="localFilters.sort" placeholder="Ordenar por" @ionChange="emitFilters">
          <ion-select-option value="last_seen_at">Visto por última vez</ion-select-option>
          <ion-select-option value="first_seen_at">Visto por primera vez</ion-select-option>
          <ion-select-option value="count">Cantidad de eventos</ion-select-option>
          <ion-select-option value="users_affected">Usuarios afectados</ion-select-option>
        </ion-select>
      </ion-col>
    </ion-row>
  </div>
</template>

<script setup lang="ts">
import { IonCol, IonInput, IonRow, IonSelect, IonSelectOption } from '@ionic/vue';
import { computed, onMounted, ref, watch } from 'vue';
import { useProjectsStore } from '@/stores/projects';
import type { IssueFilters } from '@/types';

interface Props {
  modelValue: IssueFilters;
  /**
   * Hides the project filter: a list scoped to a project cannot be
   * taken to another one.
   */
  hideProject?: boolean;
}

interface Emits {
  'update:modelValue': [value: IssueFilters];
}

const props = defineProps<Props>();
const emit = defineEmits<Emits>();

const projectsStore = useProjectsStore();
const localFilters = ref<IssueFilters>({ ...props.modelValue });

const debouncedEmit = debounce(() => {
  emit('update:modelValue', { ...localFilters.value });
}, 300);

function emitFilters(): void {
  emit('update:modelValue', { ...localFilters.value });
}

/**
 * The project filter holds a number, but the option of the select holds
 * a string: the value of the select is translated on the way in and on
 * the way out.
 */
const projectValue = computed(() => (
  localFilters.value.project_id ? String(localFilters.value.project_id) : ''
));

function handleProjectChange(event: CustomEvent): void {
  const value = event.detail.value as string;
  localFilters.value.project_id = value ? Number(value) : undefined;
  emitFilters();
}

onMounted(async () => {
  if (projectsStore.list.length === 0) {
    try {
      await projectsStore.fetchAll();
    } catch {
      // The project list is a convenience of the filter: a failure here
      // must not take the issue list down with it.
    }
  }
});

watch(() => props.modelValue, (newVal) => {
  localFilters.value = { ...newVal };
}, { deep: true });

function debounce<T extends (...args: unknown[]) => void>(fn: T, delay: number): T {
  let timeoutId: ReturnType<typeof setTimeout>;
  return ((...args: unknown[]) => {
    clearTimeout(timeoutId);
    timeoutId = setTimeout(() => fn(...args), delay);
  }) as T;
}
</script>
