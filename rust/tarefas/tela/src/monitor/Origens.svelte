<script lang="ts">
    import Escolha from './Escolha.svelte';
    import { monitor } from './estado.svelte';
</script>

<Escolha nome="De onde vem" opcoes={[['monitor', 'Do monitor'], ['alertas', 'Alertas recebidos']]} valor={monitor.alertas ? 'alertas' : 'monitor'}
         escolher={(v) => monitor.ir({ ver: 'incidentes', ...(v === 'alertas' ? { origem: 'alertas' } : {}) })} />
