<?php
/**
 * Illustration de l'écran de connexion : la fenêtre du stock (indicateurs, niveaux par article, mouvements de la
 * semaine) et les rayonnages du dépôt. Purement décorative : aucun texte, donc rien à traduire.
 */
?>
<svg class="login-art" viewBox="0 0 580 360" role="presentation" focusable="false" aria-hidden="true">
    <defs>
        <linearGradient id="la-glass" x1="0" y1="0" x2="0" y2="1">
            <stop offset="0" stop-color="#fff" stop-opacity=".16"/>
            <stop offset="1" stop-color="#fff" stop-opacity=".06"/>
        </linearGradient>
    </defs>

    <!-- Fenêtre du stock -->
    <g class="login-art__window">
        <rect x="16" y="44" width="384" height="264" rx="14" fill="url(#la-glass)" stroke="#fff" stroke-opacity=".26"/>
        <circle cx="36" cy="64" r="4" fill="#fff" fill-opacity=".45"/>
        <circle cx="50" cy="64" r="4" fill="#fff" fill-opacity=".3"/>
        <circle cx="64" cy="64" r="4" fill="#fff" fill-opacity=".2"/>
        <!-- Indicateurs -->
        <g fill="#fff">
            <rect x="34" y="84" width="108" height="52" rx="8" fill-opacity=".14"/>
            <rect x="154" y="84" width="108" height="52" rx="8" fill-opacity=".14"/>
            <rect x="274" y="84" width="108" height="52" rx="8" fill-opacity=".14"/>
            <rect x="46" y="96" width="44" height="6" rx="3" fill-opacity=".45"/>
            <rect x="46" y="110" width="64" height="12" rx="4" fill-opacity=".85"/>
            <rect x="166" y="96" width="52" height="6" rx="3" fill-opacity=".45"/>
            <rect x="166" y="110" width="40" height="12" rx="4" fill-opacity=".85"/>
            <rect x="286" y="96" width="40" height="6" rx="3" fill-opacity=".45"/>
            <rect x="286" y="110" width="56" height="12" rx="4" fill="#F4B740" fill-opacity=".95"/>
        </g>
        <!-- Niveaux par article -->
        <g>
            <rect x="34" y="152" width="200" height="138" rx="8" fill="#fff" fill-opacity=".1"/>
            <g fill="#fff" fill-opacity=".5">
                <rect x="46" y="168" width="60" height="6" rx="3"/>
                <rect x="46" y="194" width="48" height="6" rx="3"/>
                <rect x="46" y="220" width="66" height="6" rx="3"/>
                <rect x="46" y="246" width="40" height="6" rx="3"/>
                <rect x="46" y="272" width="54" height="6" rx="3"/>
            </g>
            <g fill="#fff" fill-opacity=".16">
                <rect x="124" y="166" width="98" height="10" rx="5"/>
                <rect x="124" y="192" width="98" height="10" rx="5"/>
                <rect x="124" y="218" width="98" height="10" rx="5"/>
                <rect x="124" y="244" width="98" height="10" rx="5"/>
                <rect x="124" y="270" width="98" height="10" rx="5"/>
            </g>
            <rect x="124" y="166" width="82" height="10" rx="5" fill="#7BD3A4"/>
            <rect x="124" y="192" width="58" height="10" rx="5" fill="#7BD3A4"/>
            <rect x="124" y="218" width="24" height="10" rx="5" fill="#F4B740"/>
            <rect x="124" y="244" width="70" height="10" rx="5" fill="#7BD3A4"/>
            <rect x="124" y="270" width="8" height="10" rx="5" fill="#F28B82"/>
        </g>
        <!-- Mouvements de la semaine : entrées et sorties -->
        <g>
            <rect x="246" y="152" width="136" height="138" rx="8" fill="#fff" fill-opacity=".1"/>
            <g fill="#fff" fill-opacity=".85">
                <rect x="260" y="232" width="10" height="44" rx="2"/>
                <rect x="290" y="212" width="10" height="64" rx="2"/>
                <rect x="320" y="240" width="10" height="36" rx="2"/>
                <rect x="350" y="196" width="10" height="80" rx="2"/>
            </g>
            <g fill="#fff" fill-opacity=".4">
                <rect x="272" y="248" width="10" height="28" rx="2"/>
                <rect x="302" y="236" width="10" height="40" rx="2"/>
                <rect x="332" y="222" width="10" height="54" rx="2"/>
                <rect x="362" y="230" width="10" height="46" rx="2"/>
            </g>
            <rect x="258" y="166" width="56" height="6" rx="3" fill="#fff" fill-opacity=".45"/>
        </g>
    </g>

    <!-- Rayonnage du dépôt -->
    <g class="login-art__phone">
        <g stroke="#fff" stroke-opacity=".55" stroke-width="4" stroke-linecap="round">
            <line x1="430" y1="96" x2="430" y2="330"/>
            <line x1="562" y1="96" x2="562" y2="330"/>
            <line x1="424" y1="170" x2="568" y2="170"/>
            <line x1="424" y1="250" x2="568" y2="250"/>
            <line x1="424" y1="330" x2="568" y2="330"/>
        </g>
        <g stroke="#fff" stroke-opacity=".5" stroke-width="1.5">
            <rect x="442" y="126" width="46" height="42" rx="4" fill="#fff" fill-opacity=".22"/>
            <rect x="496" y="138" width="54" height="30" rx="4" fill="#fff" fill-opacity=".14"/>
            <rect x="442" y="214" width="34" height="34" rx="4" fill="#fff" fill-opacity=".14"/>
            <rect x="484" y="200" width="40" height="48" rx="4" fill="#fff" fill-opacity=".26"/>
            <rect x="530" y="222" width="24" height="26" rx="4" fill="#fff" fill-opacity=".14"/>
            <rect x="446" y="286" width="60" height="42" rx="4" fill="#fff" fill-opacity=".2"/>
            <rect x="514" y="298" width="38" height="30" rx="4" fill="#fff" fill-opacity=".12"/>
        </g>
        <g stroke="#fff" stroke-opacity=".5" stroke-width="1.5" stroke-linecap="round">
            <line x1="465" y1="126" x2="465" y2="140"/>
            <line x1="504" y1="200" x2="504" y2="214"/>
            <line x1="476" y1="286" x2="476" y2="300"/>
        </g>
    </g>
</svg>
