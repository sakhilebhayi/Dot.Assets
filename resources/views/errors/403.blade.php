@php($why = trim((string) ($exception?->getMessage() ?? '')))
<x-error-layout :code="403" :rich="true" heading="You don't have access to this" :message="$why !== '' ? $why : 'This page belongs to a different account, needs a role you do not have, or needs you to sign in first. If you think that is wrong, ask whoever owns it.'" />
