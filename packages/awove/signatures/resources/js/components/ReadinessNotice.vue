<script setup lang="ts">
import { t } from "@/lib/i18n";
import type { Readiness } from "../types";
defineProps<{ readiness?: Readiness; issues?: string[] }>();
</script>
<template>
    <section
        v-if="
            readiness?.issues?.length ||
            issues?.length ||
            readiness?.warnings?.length
        "
        class="crm-notice-panel crm-flow"
        :aria-label="t('Signing readiness')"
    >
        <strong>{{ t("Signing readiness") }}</strong>
        <ul v-if="readiness?.issues?.length || issues?.length">
            <li
                v-for="(issue, index) in [
                    ...(readiness?.issues ?? []),
                    ...(issues ?? []),
                ]"
                :key="index"
            >
                {{ t(issue) }}
            </li>
        </ul>
        <ul v-if="readiness?.warnings?.length">
            <li v-for="(warning, index) in readiness.warnings" :key="index">
                {{ t(warning) }}
            </li>
        </ul>
    </section>
</template>
