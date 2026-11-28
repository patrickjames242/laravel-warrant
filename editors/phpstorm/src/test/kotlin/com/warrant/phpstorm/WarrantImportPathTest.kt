package com.warrant.phpstorm

import com.intellij.openapi.project.Project
import com.intellij.openapi.vfs.VirtualFile
import com.intellij.openapi.vfs.VirtualFileManager
import com.intellij.testFramework.fixtures.BasePlatformTestCase
import com.intellij.testFramework.replaceService
import com.warrant.phpstorm.lsp.WarrantImportPathGotoHandler
import com.warrant.phpstorm.lsp.WarrantServerQueries
import org.eclipse.lsp4j.Location
import org.eclipse.lsp4j.Position
import org.eclipse.lsp4j.Range

/**
 * Cmd/Ctrl-click on an import path asks the server for the definition at the
 * path, and goes to the files it answers with.
 */
class WarrantImportPathTest : BasePlatformTestCase() {

    /** Answers every definition with [target], and remembers where it was asked. */
    private class DefinitionServer(project: Project, private val target: VirtualFile) : WarrantServerQueries(project) {
        val asked = mutableListOf<Int>()

        override fun definitionAt(hostFile: VirtualFile, hostOffset: Int): List<Location> {
            asked.add(hostOffset)
            return listOf(Location(target.url, Range(Position(0, 0), Position(0, 0))))
        }

        override fun fileOf(uri: String): VirtualFile? = VirtualFileManager.getInstance().findFileByUrl(uri)
    }

    private fun targetsAtCaret(fileName: String, text: String): Pair<List<String>, List<Int>> {
        val roles = myFixture.addFileToProject("roles.warrant", "for documents { they can view }").virtualFile
        val server = DefinitionServer(project, roles)
        project.replaceService(WarrantServerQueries::class.java, server, testRootDisposable)
        myFixture.configureByText(fileName, text)

        val offset = myFixture.caretOffset
        val element = myFixture.file.findElementAt(offset)
        val targets = WarrantImportPathGotoHandler().getGotoDeclarationTargets(element, offset, myFixture.editor)

        return (targets?.map { it.containingFile.name } ?: emptyList()) to server.asked
    }

    fun testGoesFromAnUnquotedImportPathToTheFileItNames() {
        val (targets, asked) = targetsAtCaret("main.warrant", "@import ./ro<caret>les\n\nfor documents { }")
        assertEquals(listOf("roles.warrant"), targets)
        assertEquals(listOf(8), asked)
    }

    fun testAsksAtAQuotedPathPastItsQuote() {
        val (targets, asked) = targetsAtCaret("main.warrant", "@import './ro<caret>les'\n\nfor documents { }")
        assertEquals(listOf("roles.warrant"), targets)
        assertEquals(listOf(9), asked)
    }

    fun testGoesFromAWarrantImportCallInPhp() {
        val (targets, asked) = targetsAtCaret("rules.php", "<?php\nreturn warrant_import('./ro<caret>les');\n")
        assertEquals(listOf("roles.warrant"), targets)
        assertEquals(listOf(29), asked)
    }

    fun testLeavesAnyOtherStringAlone() {
        val (targets, asked) = targetsAtCaret("rules.php", "<?php\nreturn other_call('./ro<caret>les');\n")
        assertEquals(emptyList<String>(), targets)
        assertEquals(emptyList<Int>(), asked)
    }
}
