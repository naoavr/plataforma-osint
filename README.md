# IDD Recon v1.4.0

Plataforma interna da IDDigital para pesquisar usernames em milhares de sites.
Junta as bases do **WhatsMyName**, **Sherlock** e **Maigret** numa só e valida
diariamente cada regra para reduzir falsos positivos.

Desde a v1.1.0 também pesquisa **emails**: Holehe (≈120 serviços) e, desde a v1.4.0, o
user-scanner (≈160 serviços, mantido) + verificações nativas (domínio/MX/SPF/DMARC, perfil Gravatar
e, com chave API, Have I Been Pwned).

> Uses data from the WhatsMyName project (CC BY-SA 4.0), Sherlock (MIT) and Maigret (MIT).
> Email checks: Holehe (GPL-3.0) and user-scanner (MIT), executados como processos separados, sem alterações.

## Requisitos

- VM **Debian 12** dedicada (2 vCPU / 2 GB RAM chegam), com acesso à Internet
- De preferência um IP de saída próprio: cada pesquisa faz centenas ou milhares de pedidos

## Instalação

```bash
unzip iddrecon-v1.4.0.zip && cd iddrecon
sudo bash install/install.sh --domain recon.exemplo.pt --email marco@iddigital.pt --admin marco [--scan-workers 2]
```

⚠️ O script **altera o sistema**: instala nginx, PHP-FPM e extensões, cria o utilizador
`iddrecon`, copia a aplicação para `/var/www/iddrecon`, cria a venv `/opt/iddrecon-venv` com o
Holehe e o user-scanner, cria um pool PHP-FPM, o site nginx,
os serviços `iddrecon-worker@maint` e `iddrecon-worker@scan` (+ `@scan2`… conforme `--scan-workers`), e os timers de sincronização
(semanal) e autoteste (diário). Com `--email` pede também certificado Let's Encrypt.

No fim pede a password do utilizador admin, descarrega as três bases e põe o primeiro
autoteste na fila (30–60 min).

### Atualizar

Extrair a versão nova e voltar a correr o mesmo comando. A pasta `data/` (base de dados SQLite)
é mantida e migrada automaticamente.

### Atualizar a partir do GitHub (v1.2.0 ou mais recente)

1. No GitHub: Settings → Developer settings → Personal access tokens → **Fine-grained tokens** →
   «Generate new token», com acesso **só a este repositório** e a permissão **Contents: Read-only**.
2. Na plataforma: Definições → Atualizações (GitHub) → colar a chave.
3. Em **Atualizações**: «Verificar agora» e, se houver versão nova, «Atualizar para a vX.Y.Z».

A verificação também corre todos os dias (com o autoteste); quando há versão nova aparece
«Nova versão» no topo para os admins. A instalação é feita pelo serviço `iddrecon-update`
(root): espera que terminem as pesquisas em curso, descarrega o ZIP com a chave, confirma o
SHA-256 e corre o `install.sh` da versão nova com as opções guardadas em `/etc/iddrecon/install.conf`.
Numa atualização, a configuração do nginx (incluindo o HTTPS do certbot) é mantida.

A primeira vez que se passa para a v1.2.0 tem de ser à mão (o serviço de atualização ainda não existe).

## Como funciona

| Peça | Função |
|---|---|
| `lib/Importer.php` | Converte as 3 bases para um formato único (placeholder `{u}`) e funde-as por domínio |
| `lib/Checker.php` | Motor `curl_multi`: pedidos em paralelo e avaliação (modos `wmn`, `status`, `message`, `redirect`) |
| `lib/Autotest.php` | Testa cada regra com um username que existe e outro inventado; o site passa a usar a melhor regra |
| `lib/EmailScan.php` | Pesquisa por email: corre o Holehe (`cli/holehe_runner.py`), o user-scanner (`cli/userscanner_runner.py`) e as verificações nativas; autoteste negativo (email inventado) e positivo (contas de teste) |
| `cli/worker.php` | Worker systemd: instâncias `scan`, `scan2`… (pesquisas em paralelo) e `maint` (sincronização, autoteste e limpeza) |

**Âmbitos de pesquisa**
- **Rápido**: sites do WMN/Sherlock e os mais populares do Maigret (~900)
- **Normal**: + todos os sites próprios do Maigret (~3300)
- **Completo**: + fóruns e instâncias (Discourse, XenForo, Mastodon, phpBB…) (~16 000)

**Fiabilidade nos resultados**
- *validado*: a regra passou no último autoteste
- *confirmar*: a regra falhou no último autoteste; abrir o link e verificar
- os sites que falham N autotestes diários seguidos são desativados automaticamente (configurável);
  erros de ligação e bloqueios contam como «inconclusivo», não como falha
- sites de pesquisa aproximada (ex.: op.gg) aparecem como «Incerto»

**Pesquisa por email**
- escreva um email na caixa de pesquisa (o modo muda sozinho)
- cada módulo diz se o email está registado no serviço; alguns devolvem parte do telefone/email de recuperação
- o autoteste diário faz duas passagens: um email inventado (quem diz «existe» dá falso positivo) e as
  contas de teste indicadas em Definições → Email (até 5 emails seus). Um módulo que nunca encontra
  nenhuma conta de teste fica «Sem confirmação»; um que deixa de encontrar uma conta que encontrava
  fica «Em falha» (regressão). Os módulos marcados como «esperado» (★) têm de encontrar uma conta de teste
- os módulos do user-scanner que podem avisar o dono do email (recuperação de password, etc.) nunca correm
- botão «Pesquisar username» faz a ponte para a pesquisa por username com a parte antes do @

**Atrás de Cloudflare Tunnel ou de um proxy**
- em Definições → «Proxies de confiança», indique o IP do proxy (ex.: `127.0.0.1` se o `cloudflared`
  corre na própria VM); o login e a auditoria passam a usar o IP real do utilizador

**Imagens** (menu Imagens; não faz reconhecimento facial)
- carregar uma foto (ou indicar o link) → metadados EXIF/XMP/PNG, GPS com mapa, sinais de edição ou de geração por IA
- pesquisa inversa no Google Lens, Yandex, Bing e TinEye; para imagens carregadas cria-se um link público temporário
  (por omissão 30 min) que os motores usam para ir buscar a imagem — exige que a plataforma seja acessível da Internet
- API do TinEye (opcional, paga) guarda os resultados na imagem
- «Comparar avatares» numa pesquisa de username: abre os perfis encontrados, descarrega as fotos de perfil e agrupa
  as contas que usam a mesma foto (pHash/dHash); logótipos e avatares por omissão são ignorados
- cada imagem é comparada com os avatares já obtidos ("esta foto é o avatar destas contas")
- as descargas só vão a endereços públicos (nunca à rede interna) e as imagens ficam em `data/`, servidas com login

## Comandos úteis (no servidor)

```bash
# só leitura
systemctl status 'iddrecon-worker@*'
journalctl -u iddrecon-worker@scan -f
systemctl list-timers 'iddrecon-*'
runuser -u iddrecon -- php /var/www/iddrecon/cli/user.php list

# alteram dados
runuser -u iddrecon -- php /var/www/iddrecon/cli/user.php add ana user     # novo utilizador
runuser -u iddrecon -- php /var/www/iddrecon/cli/user.php passwd marco     # mudar password
runuser -u iddrecon -- php /var/www/iddrecon/cli/enqueue.php sync          # sincronizar já
runuser -u iddrecon -- php /var/www/iddrecon/cli/enqueue.php autotest      # autotestar já
/opt/iddrecon-venv/bin/pip install --upgrade holehe 'user-scanner>=1.5.2,<2'   # atualizar os motores de email
```

## Notas

- Um resultado «encontrado» significa que existe uma conta com esse username no site.
  Não prova que pertence à mesma pessoa.
- Todas as pesquisas, exportações e alterações ficam registadas em **Auditoria**.
- As regras manuais (Sites → Adicionar site) nunca são alteradas pelas sincronizações.

## Alterações

- **1.4.0** — Pesquisa por email mais fiável:
  - segundo motor: user-scanner (MIT, mantido, ≈160 serviços); os módulos que podem avisar o dono do email nunca correm
  - autoteste positivo com contas de teste do administrador (Definições → Email; na base de dados fica só o hash):
    deteta os módulos que dizem sempre «não existe», que antes pareciam saudáveis
  - novos estados: «Sem confirmação» (sem falsos positivos mas nunca encontrou uma conta real) e regressão
    (deixou de encontrar uma conta que encontrava); módulos «esperados» (★)
  - página Módulos de email: motor, conta de teste, filtros por estado e por motor; Holehe e user-scanner podem ser desligados
  - opção «Incluir sites adultos» na pesquisa por email; resultados duplicados do Holehe ignorados
  - os módulos que só tinham «OK» por não darem falsos positivos passam a «Sem confirmação» até haver contas de teste
- **1.3.0** — Módulo de imagens:
  - pesquisa inversa (Google Lens, Yandex, Bing, TinEye) com link público temporário para imagens carregadas
  - metadados EXIF/XMP/PNG, GPS com mapa e sinais de edição/IA (software, datas, histórico XMP,
    IPTC DigitalSourceType, parâmetros do Stable Diffusion/ComfyUI, C2PA, miniatura recortada)
  - API do TinEye (opcional) com resultados guardados
  - comparação de avatares entre as contas encontradas (automática no fim de cada pesquisa de username)
  - imagens e grupos de avatares nos casos, no histórico e nas exportações (JSON e relatório)
  - descargas seguras: só http(s), nunca para endereços internos, tamanho limitado
  - instalador: instala `php-gd`, limite de carregamento de 24 MB (também em instalações existentes)
  - correções pendentes da 1.2.1: mensagens do instalador mostravam «v13 (trixie)» em Debian 13;
    a chave do GitHub passou a ser opcional (repositório público)

- **1.2.0** — Atualizações a partir do GitHub:
  - página «Atualizações» (admin): versão instalada, última release, notas e botão «Atualizar»
  - repositório privado: chave de acesso (fine-grained token, só leitura) guardada nas definições
  - ZIP verificado (tamanho, SHA-256 do GitHub, versão e caminhos) antes de instalar
  - instalação feita como root pelo serviço `iddrecon-update`, depois de terminarem as pesquisas em curso
  - verificação diária e aviso «Nova versão» no topo
  - instalador: guarda as opções em `/etc/iddrecon/install.conf`; numa atualização mantém o site nginx
    (e o HTTPS do certbot) e só volta a pedir certificado se indicar `--email`; instala `php-zip`

- **1.1.2** — Segunda revisão:
  - atualização põe uma sincronização na fila (aplica logo as alterações da importação)
  - autoteste diário volta a testar os sites desativados automaticamente, seja qual for o âmbito
  - limpeza e autoteste de email correm todos os dias, mesmo com o autoteste de sites desligado
  - só o autoteste diário conta para a desativação automática (sites e módulos de email)
  - emails começados por «-» já funcionam no Holehe; Gravatar com SHA-256
  - cancelar no arranque de uma pesquisa já não é ignorado; workers dão sinal de vida em todos os trabalhos
  - proxies de confiança (IP real atrás de Cloudflare Tunnel/proxy)
  - formulário de regra manual mantém os valores após erro; não se apagam pesquisas em curso
  - CSV protegido contra fórmulas; só links http(s); logrotate do log PHP

- **1.1.1** — Revisão completa:
  - motor: deixou de confundir páginas normais da Cloudflare com bloqueios; HEAD corrigido; só http/https;
    regex no formato Python (`{,n}`) aceite; sites de pesquisa aproximada marcados como «Incerto»
  - autoteste: erros/bloqueios são inconclusivos e não desativam sites; desativação só no autoteste diário;
    username inventado compatível com o formato de cada site; âmbito por omissão Rápido + Normal
  - importação: serviços diferentes da mesma origem no mesmo domínio já não são fundidos (+106 verificações)
  - email: módulos desativados já não são executados; autoteste dos nativos; Gravatar duplicado desligado;
    suporte a proxy SOCKS; autoteste de email pode entrar na fila durante o autoteste de sites
  - vários workers de pesquisa em paralelo (`--scan-workers`), retenção configurável de pesquisas e auditoria
  - interface: «Testar» aceita usernames com espaços, «Cancelar» só onde tem efeito, lista de resultados
    sempre redesenhada, permissões nas pesquisas de outros utilizadores, nome da conta sem password,
    instrução correta na página de login

- **1.1.0** — Pesquisa por email (Holehe + MX/SPF/DMARC + Gravatar + HIBP opcional), página
  «Email» com saúde dos módulos e autoteste, exportações e casos com resultados de email,
  ponte email → username. Correção: rollback de transações quando um trabalho falha.
- **1.0.0** — Pesquisa de usernames (WhatsMyName + Sherlock + Maigret), autoteste das regras,
  casos, exportação, backoffice, instalador Debian 12.
