#!/usr/bin/env bash
# Executar no Shell do nó Proxmox, como administrador. Somente leitura.
# Não lê chaves, environment, configurações de autenticação ou cloudflared.
set -u
export LC_ALL=C
python3 - <<'PYTHON'
import json, subprocess, socket
node=socket.gethostname().split('.')[0]
def consulta(nome,cmd,campos=None):
    try:
        p=subprocess.run(cmd,capture_output=True,text=True,timeout=20)
        if p.returncode: print(json.dumps({nome:{'estado':'não confirmado','codigo':p.returncode}},ensure_ascii=False)); return
        dados=json.loads(p.stdout)
        if campos:
            filtrar=lambda d:{k:d[k] for k in campos if k in d}
            dados=[filtrar(x) for x in dados] if isinstance(dados,list) else filtrar(dados)
        # cpuinfo traz a lista inteira de flags do processador: fica só o que dimensiona a VM.
        if isinstance(dados,dict) and isinstance(dados.get('cpuinfo'),dict):
            dados['cpuinfo']={k:dados['cpuinfo'][k] for k in ('model','sockets','cores','cpus') if k in dados['cpuinfo']}
        print(json.dumps({nome:dados},ensure_ascii=False))
    except Exception: print(json.dumps({nome:'não confirmado'},ensure_ascii=False))
print(json.dumps({'no':node,'escopo':'somente leitura; sem credenciais'},ensure_ascii=False))
# O total de CPUs do nó vem em cpuinfo; maxcpu só existe na listagem do cluster.
consulta('capacidade',['pvesh','get',f'/nodes/{node}/status','--output-format','json'],['cpu','cpuinfo','loadavg','memory','rootfs','swap','pveversion'])
consulta('armazenamento',['pvesh','get',f'/nodes/{node}/storage','--output-format','json'],['storage','type','active','enabled','total','used','avail','content','shared'])
consulta('ocupacao',['pvesh','get','/cluster/resources','--type','vm','--output-format','json'],['vmid','name','node','status','type','maxmem','maxdisk','maxcpu'])
consulta('proximo_vmid',['pvesh','get','/cluster/nextid','--output-format','json'])
consulta('rede',['pvesh','get',f'/nodes/{node}/network','--output-format','json'],['iface','type','active','autostart','address','cidr','gateway','bridge_ports','bridge_vlan_aware','vlan-id','vlan-raw-device'])
consulta('rotas',['ip','-j','route','show'],['dst','gateway','dev','prefsrc'])
consulta('backup_jobs',['pvesh','get','/cluster/backup','--output-format','json'],['id','enabled','storage','schedule','mode','compress','prune-backups','vmid','all','node'])
PYTHON
