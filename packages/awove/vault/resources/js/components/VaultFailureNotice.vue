<script setup lang="ts">
import { computed } from "vue";
import { t } from "@/lib/i18n";
import type { VaultFailure } from "../security";
const props = defineProps<{ failure: VaultFailure }>();
const supportCode = computed(
    () => `VLT_${props.failure.service}_${props.failure.status}`,
);
const service = computed(() => {
    const alias = props.failure.service;
    if (alias.startsWith("AUTH_")) return t("Vault authentication");
    if (alias.startsWith("ACTIVITY_")) return t("Activity history");
    if (alias.startsWith("BOARD_")) return t("Board history");
    if (alias.startsWith("MONDAY_")) return t("Monday import");
    if (alias.startsWith("WORKDOC_")) return t("Monday workdocs");
    if (alias.startsWith("HISTORY_")) return t("Source history");
    return t("Vault access");
});
</script>
<template>
    <p class="crm-notice" role="alert" data-vault-failure>
        {{
            t(
                "The Vault was locked because {service} could not be verified. Sensitive content was cleared.",
                { service },
            )
        }}
        {{ t("Support code") }}:
        <bdi dir="ltr">{{ supportCode }}</bdi>
    </p>
</template>
