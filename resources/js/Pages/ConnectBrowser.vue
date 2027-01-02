<template>
    <Head title="Connect the NMR dataset browser" />

    <jet-authentication-card class="index_beams">
        <template #logo>
            <jet-authentication-card-logo />
        </template>

        <h1 class="text-lg font-semibold text-gray-900">
            Connect the NMR dataset browser
        </h1>
        <p class="mt-2 text-sm text-gray-600">
            <b>{{ host }}</b> would like to use the nmrXiv account
            <b>{{ account }}</b
            ><template v-if="team">, team {{ team }}</template
            >. It will be able to
        </p>
        <ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-gray-600">
            <li>
                submit and publish samples in your name, each time after you
                have confirmed them there
            </li>
            <li>see your name and how your submissions are doing</li>
        </ul>
        <p class="mt-3 text-sm text-gray-600">
            You can end this at any time there, or under
            <Link
                :href="route('api-tokens.index')"
                class="text-primary-600 underline hover:text-primary-800"
                >API tokens</Link
            >.
        </p>

        <form
            class="mt-5 flex flex-wrap items-center justify-end gap-3"
            @submit.prevent="form.post(route('connect.nmr-data.store'))"
        >
            <button
                type="button"
                class="mr-auto text-sm text-gray-600 underline hover:text-gray-900"
                @click="useAnother"
            >
                Use another account
            </button>
            <jet-button :disabled="form.processing">Connect</jet-button>
        </form>
    </jet-authentication-card>
</template>

<script setup>
/** Where a person agrees that the NMR dataset browser publishes samples in their name. */
import { computed } from "vue";
import { Head, Link, router, useForm, usePage } from "@inertiajs/vue3";
import JetAuthenticationCard from "@/Jetstream/AuthenticationCard.vue";
import JetAuthenticationCardLogo from "@/Jetstream/AuthenticationCardLogo.vue";
import JetButton from "@/Jetstream/Button.vue";

const props = defineProps({
    /** redirect_uri, state and code_challenge, which go back to the server as they came. */
    given: { type: Object, required: true },
    host: { type: String, required: true },
    team: { type: String, default: null },
});

const form = useForm({ ...props.given });
const account = computed(() => {
    const { user } = usePage().props.auth;

    return `${user.first_name} ${user.last_name}`.trim() || user.username;
});

function useAnother() {
    const here = window.location.href;
    router.post(
        route("logout"),
        {},
        { onFinish: () => window.location.assign(here) }
    );
}
</script>
