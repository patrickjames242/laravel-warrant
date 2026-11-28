package com.warrant.phpstorm.lsp

import com.intellij.codeInsight.navigation.actions.GotoDeclarationHandler
import com.intellij.lang.injection.InjectedLanguageManager
import com.intellij.openapi.editor.Editor
import com.intellij.psi.PsiElement
import com.intellij.psi.PsiManager
import com.intellij.psi.util.PsiTreeUtil
import com.jetbrains.php.lang.psi.elements.FunctionReference
import com.jetbrains.php.lang.psi.elements.MethodReference
import com.jetbrains.php.lang.psi.elements.StringLiteralExpression
import com.warrant.phpstorm.WarrantTokenTypes

/**
 * Cmd/Ctrl-click on an import path goes to the rule files it names: the path
 * after `@import` in Warrant text, and the string a `warrant_import()` call in
 * PHP passes. Which files a path names is the language server's to say, since
 * only it knows the project's base path and aliases, so it is asked for the
 * definition at the path.
 */
class WarrantImportPathGotoHandler : GotoDeclarationHandler {

    override fun getGotoDeclarationTargets(sourceElement: PsiElement?, offset: Int, editor: Editor?): Array<PsiElement>? {
        val element = sourceElement ?: return null
        val pathStart = importPathStart(element) ?: return null
        val project = element.project
        val injection = InjectedLanguageManager.getInstance(project)
        val hostFile = injection.getTopLevelFile(element)?.virtualFile ?: return null
        val queries = WarrantServerQueries.getInstance(project)
        val psi = PsiManager.getInstance(project)

        return queries.definitionAt(hostFile, injection.injectedToHost(element, pathStart))
            .mapNotNull { location -> queries.fileOf(location.uri)?.let(psi::findFile) }
            .toTypedArray<PsiElement>()
            .takeIf { it.isNotEmpty() }
    }

    /**
     * Where the path [element] is part of starts, past any opening quote, in
     * [element]'s own file; null when it is in no import path.
     */
    private fun importPathStart(element: PsiElement): Int? {
        if (element.node?.elementType == WarrantTokenTypes.STRING) {
            if (PsiTreeUtil.prevVisibleLeaf(element)?.text != "@import") return null

            val quoted = element.text.startsWith("'") || element.text.startsWith("\"")
            return element.textRange.startOffset + if (quoted) 1 else 0
        }

        val string = PsiTreeUtil.getParentOfType(element, StringLiteralExpression::class.java, false) ?: return null
        val call = PsiTreeUtil.getParentOfType(string, FunctionReference::class.java)

        if (call == null || call is MethodReference || call.name != "warrant_import") return null

        return string.textRange.startOffset + string.valueRange.startOffset
    }
}
